<?php
declare(strict_types=1);

namespace Bfm\Setup;

use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Read\ZipReader;
use Bfm\Core\Update\ReleaseKeys;
use Bfm\Core\Update\ShippedFiles;
use Bfm\Core\Update\UpdateFile;
use Bfm\Core\Update\UpdateFiles;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\WebReader;

/**
 * The work of the one-file setup (1.3.0, SETUP-BUILDPLAN.md Parts 2 and 3): the release fetched and proven, unpacked
 * beside the web folder, linked into the website. A step at a time, each page load doing a few seconds' worth, so a host
 * with a short time limit is no matter.
 *
 * What it knows is in state.json in its work folder, which is outside the web folder:
 *
 *   claim    the SHA-256 of the browser's token: the first to press Start is the only one answered
 *   link     whether this host follows a link: 'yes', 'no', or 'unknown' (the server cannot ask itself)
 *   way      'folder' (a new folder in the website), 'here' (the folder this file is in, when it is empty) or
 *            'address' (no link: the person gives the site an address of its own)
 *   name     the new folder's name; '' for the others
 *   home     where the private part goes, a folder that did not exist
 *   phase    start, where, notice, download, unpack, place, look, done, gone (finished or stopped, but this host
 *            would not let the file delete itself), lost (state.json cannot be read: nobody is let in)
 *   made     what was put outside the work folder, so that Stop can take away exactly that
 *
 * Nothing is unpacked that is not signed by BlueFusionMetrics' maker, and every file is held to the signed release's own
 * list. The zip's code is the release's own (core/Update, core/Files/Read), put into the setup file by setup/build.php.
 */
final class SetupRun
	{
	public const NOTICE  = 'https://bluefusionmetrics.com/download/update/';
	private const MAX_FILE = 67108864;

	/** What a website's folder may hold and still count as empty: hosts put these there themselves. */
	private const HOSTS_OWN = ['.', '..', '.well-known', 'cgi-bin', '.ftpquota', 'error_log', '.user.ini', 'php.ini'];

	/** @var array<string,mixed> */
	private array $s;

	/** @var resource|null */
	private $lock = null;

	private bool $wasMine = false;

	public function __construct(
		private readonly string $file,
		private readonly string $work,
		private readonly WebReader $web,
		private readonly ReleaseKeys $keys,
		/** @var \Closure(string):array{0:int,1:string} asks this website itself for one of its own paths */
		private readonly \Closure $ask,
		/** the version this setup was made from: an older release, however well signed, is not the newest */
		private readonly string $least = '0',
	)
		{
		$this->s = $this->load();
		}

	// ------------------------------------------------------------- what it knows

	/** @return array<string,mixed> */
	private function load(): array
		{
		$path = $this->work . '/state.json';
		$s    = is_file($path) ? json_decode((string) @file_get_contents($path), true) : [];

		// only a file that is not there means a new setup: one that cannot be read had an owner
		if (!is_array($s) || (is_file($path) && (!isset($s['phase'], $s['claim']) || !is_string($s['claim']) || preg_match('/\A[0-9a-f]{64}\z/', $s['claim']) !== 1)))
			{
			$s = ['claim' => str_repeat('0', 64), 'phase' => 'lost'];
			}

		return $s + ['claim' => null, 'link' => null, 'way' => null, 'name' => '', 'home' => null, 'phase' => 'start', 'n' => 0, 'of' => 0,
			'notice' => null, 'made' => ['home' => false, 'links' => []], 'problem' => null];
		}

	private function save(): void
		{
		$path = $this->work . '/state.json';

		if (@file_put_contents($path . '.new', json_encode($this->s, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false || !@rename($path . '.new', $path))
			{
			throw new UpdateRefused('The setup could not write down how far it is. The space your host gives you may be full.');
			}
		}

	public function get(string $what): mixed
		{
		return $this->s[$what];
		}

	/** One request at a time: a second one waits a little, then is told so. */
	public function lock(): bool
		{
		if (is_resource($this->lock))
			{
			return true;
			}

		$this->lock = @fopen($this->work . '/lock', 'c') ?: null;

		for ($i = 0; $this->lock !== null && $i < 20; $i++)
			{
			if (flock($this->lock, LOCK_EX | LOCK_NB))
				{
				$this->s = $this->load();

				return true;
				}

			usleep(100000);
			}

		is_resource($this->lock) && fclose($this->lock);
		$this->lock = null;

		return false;
		}

	/** PHP as another user than the one who put this file here: on a shared host, often one user for all its customers. */
	public function isOtherUser(): bool
		{
		return PHP_OS_FAMILY !== 'Windows' && @fileowner($this->work) !== @fileowner($this->file);
		}

	// ------------------------------------------------------------- whose it is

	public function isClaimed(): bool
		{
		return $this->s['claim'] !== null;
		}

	public function isMine(string $token): bool
		{
		return is_string($this->s['claim']) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 && hash_equals($this->s['claim'], hash('sha256', $token));
		}

	/** The first browser to press Start. Call it under lock(). */
	public function claim(): string
		{
		if ($this->isClaimed())
			{
			throw new \LogicException('claimed');
			}

		$token = bin2hex(random_bytes(32));
		$this->s['claim'] = hash('sha256', $token);
		$this->save();

		return $token;
		}

	// ------------------------------------------------------------- does this host follow a link

	/**
	 * A small folder in the work folder and a link to it beside the setup file, asked for as a browser would, and the
	 * link removed again.
	 */
	public function tryLink(): string
		{
		$id   = 'bfm-setup-try-' . substr(basename($this->work), -12);
		$try  = $this->work . '/try';
		$link = dirname($this->file) . '/' . $id;

		// left by a trial that was cut off
		if (is_link($link))
			{
			@unlink($link);
			}

		UpdateFiles::write($try . '/private.txt', "private\n");
		UpdateFiles::write($try . '/public/page.txt', "page\n");
		UpdateFiles::write($try . '/public/index.php', "<?php\necho 'php ', is_file(dirname(__DIR__) . '/private.txt') ? 'in place' : 'lost';\n");
		UpdateFiles::write($try . '/public/.htaccess', "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule ^ index.php [L]\n</IfModule>\n");

		// the work folder is closed to everyone else: a web server running as another user has to pass through it
		@chmod($this->work, 0711);
		$is = 'no';

		try
			{
			if ($this->link($try . '/public', $link))
				{
				$is = 'yes';

				foreach (['page.txt' => 'page', 'index.php' => 'php in place', 'any/page' => 'php in place'] as $path => $want)
					{
					[$status, $body] = ($this->ask)($id . '/' . $path);

					if ($status === 200 && trim($body) === $want)
						{
						continue;
						}

					// these say no; anything else (no answer, a password asked for, another page) only that it cannot be told from here
					$is = in_array($status, [403, 404, 500], true) ? 'no' : 'unknown';
					break;
					}
				}
			}
		finally
			{
			if (is_link($link))
				{
				@unlink($link);
				}

			UpdateFiles::clear($try);
			@chmod($this->work, 0700);
			}

		$this->s['link'] = $is;
		$this->s['phase'] = 'where';
		$this->save();

		return $is;
		}

	private function link(string $target, string $link): bool
		{
		return function_exists('symlink') && !file_exists($link) && !is_link($link) && @symlink(self::relative(dirname($link), $target), $link) && is_link($link);
		}

	/** From a folder to a place, by ../: a host that moves an account keeps such a link whole. */
	public static function relative(string $from, string $to): string
		{
		$plain = static fn (string $p): array => explode('/', rtrim(str_replace('\\', '/', (string) (realpath($p) ?: $p)), '/'));
		[$a, $b] = [$plain($from), $plain($to)];

		while ($a !== [] && $b !== [] && $a[0] === $b[0])
			{
			array_shift($a);
			array_shift($b);
			}

		return str_repeat('../', count($a)) . implode('/', $b);
		}

	// ------------------------------------------------------------- where it goes

	/** Is this file alone in its folder, but for what hosts put there? */
	public function isAlone(): bool
		{
		foreach (scandir(dirname($this->file)) ?: ['?'] as $f)
			{
			if (!in_array($f, self::HOSTS_OWN, true) && $f !== basename($this->file))
				{
				return false;
				}
			}

		return true;
		}

	/** Why a folder of this name cannot be made; null when it can. */
	public function wrongName(string $name): ?string
		{
		if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?\z/', $name) !== 1)
			{
			return 'Use small letters, numbers and dashes only, 40 at most, such as school.';
			}

		$at = dirname($this->file) . '/' . $name;

		return file_exists($at) || is_link($at) ? "Your website already has something called {$name}. Choose another name." : null;
		}

	/**
	 * Does the website answer at this name already, with a page that is no folder on the disk (WordPress and the like)? A
	 * website that answers any name at all in the same way tells nothing, and one that gives no answer neither.
	 */
	private function isAnswered(string $name): bool
		{
		$gone = [0, 404, 410];

		return !in_array(($this->ask)($name . '/')[0], $gone, true) && in_array(($this->ask)('bfm-' . bin2hex(random_bytes(5)) . '/')[0], $gone, true);
		}

	/** @throws UpdateRefused with why, for the person */
	public function choose(string $way, string $name): void
		{
		$no = $this->s['link'] === 'no';

		if ($way === 'folder' && !$no)
			{
			$why = $this->wrongName($name);

			if ($why !== null)
				{
				throw new UpdateRefused($why);
				}

			if ($this->isAnswered($name))
				{
				throw new UpdateRefused("Your website already has a page at {$name}. Choose another name.");
				}
			}
		elseif ($way === 'here' && !$no && $this->isAlone())
			{
			$name = '';
			}
		elseif ($way === 'address' && $no)
			{
			$name = '';
			}
		else
			{
			throw new UpdateRefused('Choose where the site goes.');
			}

		$beside = dirname($this->work);
		$home   = null;

		foreach (array_merge(['bfm'], $name === '' ? [] : ['bfm-' . $name], array_map(static fn (int $i): string => 'bfm-' . $i, range(2, 50))) as $try)
			{
			if (!file_exists($beside . '/' . $try) && !is_link($beside . '/' . $try))
				{
				$home = $beside . '/' . $try;
				break;
				}
			}

		if ($home === null)
			{
			throw new UpdateRefused('There are too many folders called bfm beside your website already.');
			}

		$this->s = ['way' => $way, 'name' => $name, 'home' => $home, 'phase' => 'notice', 'n' => 0, 'problem' => null] + $this->s;
		$this->save();
		}

	// ------------------------------------------------------------- the steps

	/** @return array{0:int,1:string} how far, in percent, and the words for it */
	public function progress(): array
		{
		$of = max(1, (int) $this->s['of']);

		return match ($this->s['phase'])
			{
			'start'    => [2, 'Looking at your website'],
			'notice'   => [5, 'Looking for the newest version'],
			'download' => [10, 'Downloading version ' . $this->s['notice']['version']],
			'unpack'   => [30 + (int) floor(60 * min(1, $this->s['n'] / $of)), 'Unpacking it'],
			'place'    => [95, 'Putting it in place'],
			default    => [100, 'Done'],
			};
		}

	/** Goes on for a few seconds. @throws UpdateRefused; the phase stays, so it can be tried again */
	public function go(float $until): void
		{
		$this->s['problem'] = null;

		try
			{
			do
				{
				$was = $this->s['phase'];

				match ($was)
					{
					'notice'   => $this->notice(),
					'download' => $this->download(),
					'unpack'   => $this->unpack($until),
					'place'    => $this->place(),
					default    => null,
					};
				$this->save();
				}
			// the download gets a page of its own, so the page before it can say what is being waited for
			while (in_array($this->s['phase'], ['unpack', 'place'], true) && microtime(true) < $until);
			}
		catch (UpdateRefused $e)
			{
			$this->s['problem'] = $e->getMessage();
			$this->save();

			throw $e;
			}
		catch (ReadError $e)
			{
			$this->s['problem'] = 'The download could not be unpacked. Try again.';
			$this->s['phase']   = 'download';
			$this->save();
			@unlink($this->work . '/release.zip');

			throw new UpdateRefused($this->s['problem']);
			}
		}

	private function notice(): void
		{
		$u   = UpdateFile::read($this->web->read(self::NOTICE, UpdateFile::MAX_BYTES, 20), $this->keys);
		$php = (string) preg_replace('/\A(\d+\.\d+\.\d+).*\z/s', '$1', PHP_VERSION);

		if (version_compare($u->version, $this->least, '<'))
			{
			throw new UpdateRefused("bluefusionmetrics.com offered version {$u->version}, which is older than this setup itself ({$this->least}), so it was not used. Try again later.");
			}

		if (version_compare($php, $u->phpMin, '<') || version_compare($php, $u->phpBelow, '>='))
			{
			throw new UpdateRefused("BlueFusionMetrics {$u->version} runs on PHP {$u->phpMin} and newer, below {$u->phpBelow}. This address runs on PHP {$php}. Your host's help desk can change that.");
			}

		$this->s['notice'] = ['version' => $u->version, 'address' => $u->zipAddress, 'bytes' => $u->zipBytes, 'sha256' => $u->zipSha256];
		$this->s['phase']  = 'download';
		}

	private function download(): void
		{
		$path = $this->work . '/release.zip';
		$n    = $this->s['notice'];

		if (!$this->isZip($path, $n))
			{
			@set_time_limit(120);
			$this->web->save($n['address'], $path, $n['bytes'], 90);

			if (!$this->isZip($path, $n))
				{
				@unlink($path);

				throw new UpdateRefused('What was downloaded is not BlueFusionMetrics as its maker signed it, so it was not used. Try again.');
				}
			}

		$this->s['phase'] = 'unpack';
		$this->s['n']     = 0;
		}

	private function isZip(string $path, array $n): bool
		{
		clearstatcache(true, $path);

		return is_file($path) && filesize($path) === $n['bytes'] && hash_file('sha256', $path) === $n['sha256'];
		}

	/** As an update does it (UpdateRun::unpack): every file on the signed release's own list, as it is there, and no other. */
	private function unpack(float $until): void
		{
		if (!$this->isZip($this->work . '/release.zip', $this->s['notice']))
			{
			$this->s['phase'] = 'download';

			return;
			}

		$new  = $this->work . '/new';
		$top  = 'bluefusionmetrics-' . $this->s['notice']['version'] . '/';
		$zip  = ZipReader::open(ByteSource::file($this->work . '/release.zip', 4 * self::MAX_FILE));
		$list = $zip->find($top . ShippedFiles::PATH) ?? throw new UpdateRefused('The download does not hold its list of files, so it was not used.');
		$text = $zip->read($list, ShippedFiles::MAX_BYTES);

		try
			{
			$files = ShippedFiles::read($text);
			}
		catch (\RuntimeException)
			{
			throw new UpdateRefused('The download\'s list of files cannot be read, so it was not used.');
			}

		if ($files->version !== $this->s['notice']['version'])
			{
			throw new UpdateRefused('The download\'s list of files is for another version, so it was not used.');
			}

		if ($this->s['n'] === 0)
			{
			UpdateFiles::clear($new);
			UpdateFiles::folder($new);
			}

		$entries = $zip->entries();
		$there   = 0;
		$this->s['of'] = count($entries);

		foreach ($entries as $i => $e)
			{
			$rel = str_starts_with($e->name, $top) ? substr($e->name, strlen($top)) : null;

			if ($rel === null)
				{
				throw new UpdateRefused('The download holds something outside its own place, so it was not used.');
				}

			if ($e->isFolder)
				{
				if ($rel !== '' && $i >= $this->s['n'])
					{
					ShippedFiles::isSafe(rtrim($rel, '/')) ? UpdateFiles::folder($new . '/' . rtrim($rel, '/')) : throw new UpdateRefused('The download holds something outside its own place, so it was not used.');
					}

				continue;
				}

			if ($rel === ShippedFiles::PATH)
				{
				continue;
				}

			$sha = $files->files[$rel] ?? throw new UpdateRefused('The download holds a file that is not in its list, so it was not used.');
			$there++;

			if ($i < $this->s['n'])
				{
				continue;
				}

			$bytes = $zip->read($e, self::MAX_FILE);

			if (hash('sha256', $bytes) !== $sha)
				{
				throw new UpdateRefused('A file of the download is not the one in its list, so it was not used.');
				}

			UpdateFiles::folder(dirname($new . '/' . $rel));

			if (@file_put_contents($new . '/' . $rel, $bytes) !== strlen($bytes))
				{
				throw new UpdateRefused('The download could not be unpacked. The space your host gives you may be full.');
				}

			if (microtime(true) >= $until)
				{
				$this->s['n'] = $i + 1;

				return;
				}
			}

		if ($there !== count($files->files))
			{
			throw new UpdateRefused('The download does not hold every file in its list, so it was not used.');
			}

		UpdateFiles::write($new . '/' . ShippedFiles::PATH, $text);
		$this->s['n']     = 0;
		$this->s['phase'] = 'place';
		}

	/** The private part beside the web folder in one go, then the links. Each is written down before it is made. */
	private function place(): void
		{
		$home = (string) $this->s['home'];
		$new  = $this->work . '/new';
		$here = dirname($this->file);

		if (is_dir($new))
			{
			if (file_exists($home) || is_link($home))
				{
				throw new UpdateRefused('Something called ' . basename($home) . ' has appeared beside your website meanwhile. Stop, and start again.');
				}

			// passwords, the token, logs, uploads: PHP reads them, nobody else has to
			@chmod($new . '/config', 0700);
			@chmod($new . '/storage', 0700);
			$this->s['made']['home'] = true;
			$this->save();

			if (!@rename($new, $home))
				{
				$this->s['made']['home'] = false;

				throw new UpdateRefused('The site could not be put beside your website. Try again.');
				}
			}

		if ($this->s['way'] === 'folder')
			{
			$links = [$this->s['name'] => $home . '/public'];
			}
		elseif ($this->s['way'] === 'here')
			{
			$links = [];

			// index.php last: until then the folder shows nothing half made
			foreach (scandir($home . '/public') ?: [] as $f)
				{
				if ($f !== '.' && $f !== '..' && $f !== 'index.php')
					{
					$links[$f] = $home . '/public/' . $f;
					}
				}

			$links['index.php'] = $home . '/public/index.php';
			}
		else
			{
			$links = [];
			}

		foreach ($links as $name => $target)
			{
			$name = (string) $name;

			if (in_array($name, $this->s['made']['links'], true) && is_link($here . '/' . $name))
				{
				continue;
				}

			if (file_exists($here . '/' . $name) || is_link($here . '/' . $name))
				{
				throw new UpdateRefused("Your website now has something called {$name}. Stop, and start again with another name.");
				}

			$this->s['made']['links'][] = $name;
			$this->save();

			if (!$this->link($target, $here . '/' . $name))
				{
				throw new UpdateRefused('Your host would not let the setup make its link. Try again, or stop.');
				}
			}

		$this->s['phase'] = $this->s['way'] === 'address' ? 'done' : 'look';

		if ($this->s['phase'] === 'look')
			{
			[$status, $body] = ($this->ask)(($this->s['name'] === '' ? '' : $this->s['name'] . '/') . 'install.php');

			if ($status === 200 && str_contains($body, '<h1>Requirements</h1>'))
				{
				$this->s['phase'] = 'done';
				}
			}
		}

	/** The person has looked at the installer in the browser, since the server could not ask itself. */
	public function seen(bool $works): void
		{
		if ($this->s['phase'] !== 'look')
			{
			return;
			}

		if (!$works)
			{
			$this->unlinkAll();
			$this->s['way']  = 'address';
			$this->s['link'] = 'no';
			$this->s['name'] = '';
			}

		$this->s['phase'] = 'done';
		$this->save();
		}

	/** The installer has been gone through to its end (InstallGuard). */
	public function isInstalled(): bool
		{
		return $this->s['home'] !== null && is_file($this->s['home'] . '/config/installed.lock');
		}

	/** Can the release that was put in place take its token from a button (1.3.0 on)? */
	public function handsOver(): bool
		{
		return $this->s['way'] !== 'address' && str_contains((string) @file_get_contents($this->s['home'] . '/public/install.php'), "=== 'handover'");
		}

	/** The installer's code (InstallGuard), for the one browser that has already proved it is the owner's. */
	public function code(): string
		{
		$path = $this->s['home'] . '/storage/install-token.txt';

		if (!is_file($path))
			{
			// closed to everyone else on this host from its first byte
			$mask = umask(0077);

			try
				{
				$ok = @file_put_contents($path, bin2hex(random_bytes(24)) . "\n") !== false;
				}
			finally
				{
				umask($mask);
				}

			if (!$ok)
				{
				throw new UpdateRefused('The setup could not write a small file. The space your host gives you may be full.');
				}
			}

		return trim((string) file_get_contents($path));
		}

	// ------------------------------------------------------------- the end

	private function unlinkAll(): void
		{
		$real = realpath($this->s['home'] . '/public');

		foreach ($this->s['made']['links'] as $name)
			{
			$at = dirname($this->file) . '/' . $name;

			// only a link, and only into the site this setup made
			if (is_link($at) && $real !== false && (realpath($at) === false || str_starts_with(realpath($at) . DIRECTORY_SEPARATOR, $real . DIRECTORY_SEPARATOR)))
				{
				@unlink($at);
				}
			}

		$this->s['made']['links'] = [];
		}

	/** Takes away everything this setup made. Never a site that is installed already. True when the file is gone too. */
	public function stop(): bool
		{
		$home = $this->s['home'];

		if ($this->hasBegun())
			{
			$this->s['phase'] = 'done';
			$this->save();

			throw new UpdateRefused('The installer has been begun, so the site is left as it is.');
			}

		// first of all: on a full disk nothing can be written down until there is room again
		@unlink($this->work . '/release.zip');

		if (is_dir($this->work . '/new'))
			{
			// not moved into place yet. A cut-off between writing "made" down and making it: what is there is somebody else's
			if ($this->s['made']['home'] === true)
				{
				$this->s['made'] = ['home' => false, 'links' => []];
				$this->save();
				}

			UpdateFiles::clear($this->work . '/new');
			}
		elseif ($home !== null && $this->s['made']['home'] === true)
			{
			$this->unlinkAll();
			UpdateFiles::clear($home);
			$this->wasMine = true;
			}

		$this->s['made'] = ['home' => false, 'links' => []];

		return $this->leave();
		}

	/** The folder this setup made, when Stop could not take all of it away; null when it is gone. */
	public function remains(): ?string
		{
		return $this->s['home'] !== null && $this->wasMine && is_dir($this->s['home']) ? basename($this->s['home']) : null;
		}

	/** Has the installer written its settings, so that the site may hold something? */
	public function hasBegun(): bool
		{
		return $this->s['home'] !== null && $this->s['made']['home'] === true && !is_dir($this->work . '/new') && is_file($this->s['home'] . '/config/config.php');
		}

	/**
	 * The setup file itself, and only then its work folder: cut off in between, it must never be there without its
	 * notes, or it would be a new setup that anyone could claim. False when the host keeps the file: then the notes stay
	 * too, and with them whose it is.
	 */
	public function leave(): bool
		{
		if ($this->s['phase'] !== 'gone')
			{
			$this->s['phase'] = 'gone';

			try
				{
				$this->save();
				}
			catch (UpdateRefused)
				{
				// a full disk: what is written down already still says whose it is
				}
			}

		@unlink($this->file);
		clearstatcache();

		if (file_exists($this->file))
			{
			return false;
			}

		if (is_resource($this->lock))
			{
			fclose($this->lock);
			$this->lock = null;
			}

		UpdateFiles::clear($this->work);

		return true;
		}
	}
