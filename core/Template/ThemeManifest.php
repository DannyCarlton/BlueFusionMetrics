<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * A theme's theme.json, read and checked (M3 Part 1, Q5 A). Read as JSON
 * only: nothing in a theme folder is run to find out what the theme is.
 *
 *   themes/<name>/theme.json             the description
 *   public/themes/<name>/...             its stylesheets, scripts and picture
 *
 *   {
 *     "name":        "default",                 the folder's name (TemplateName's rule)
 *     "title":       "BlueFusionMetrics",       1 to 80 characters, shown on the Look tab
 *     "version":     "1.0.0",                   three whole numbers
 *     "description": "The standard look.",      1 to 500 characters
 *     "author":      "Carlton Web Development", 1 to 200 characters
 *     "licence":     "Apache-2.0",              1 to 100 characters
 *     "needs":       "0.14.0",                  the oldest BlueFusionMetrics it runs on
 *     "styles":      ["css/tokens.css"],        stylesheets, in the order they load (at least one)
 *     "scripts":     ["js/x.js"],               optional: scripts every page loads, in order
 *     "dark":        true,                      whether its settings have a dark block (Part 3)
 *     "starts":      "dark",                    optional: how it looks for a visitor and for anyone who has not
 *                                               chosen Light or dark (LOOK Part 6b), one of STARTS; "device"
 *                                               when left out: as each person's device is set
 *     "picture":     "picture.png",             optional: a PNG, JPEG or WebP for the Look tab
 *     "arrangement": "top"                      optional: where the menu is and how a page is laid out,
 *                                               one of ARRANGEMENTS (LOOK Part 2); "top" when left out,
 *                                               so a theme made before 1.4.0 looks as it did
 *     "follows":     {"buttons": ["own-pill"]}     optional: which of an Owner's four colors (FourColors::NAMES)
 *                                               each of the theme's own color settings goes with (LOOK Part
 *                                               6c); one not named keeps the color the theme gave it
 *     "colors":      {"header": "#4db8f0", ...}   optional: the four colors the theme was drawn in, all of
 *                                               FourColors::NAMES, where an Owner's own start from (LOOK
 *                                               Part 6d); left out, worked out from its settings, where a
 *                                               mark may have been made darker to be seen
 *     "paper":       {"menu": 0.4}              optional: which of the four tints the page, and how strongly,
 *                                               more than 0 to 1 (LOOK Part 6d); left out, a little of the
 *                                               header's color
 *   }
 *
 * Every file named lies inside public/themes/<name>/: a path is lower-case
 * segments of letters, digits, _ - and inner dots joined by /, with the
 * right extension, and it must exist and (by realpath) stay inside that
 * folder, so a link or junction cannot reach a file elsewhere.
 *
 * read() lists every fault at once, each a sentence naming the field, as
 * ModuleManifest does for module.json, so an author fixes them in one go.
 * The Look tab (Part 6) shows the same sentences for a faulty theme.
 */
final class ThemeManifest
	{
	public const FILE = 'theme.json';

	public const FIELDS = ['name', 'title', 'version', 'description', 'author', 'licence', 'needs', 'styles', 'scripts', 'dark', 'starts', 'picture', 'arrangement', 'follows', 'colors', 'paper'];

	/**
	 * The arrangements core has (LOOK Part 2, 2026-12-29), the first the one a
	 * theme gets that names none. Each is one stylesheet of core's,
	 * public/themes/default/css/arrange-<name>.css (ThemeAssets), and its frame
	 * in core/templates/layout.tpl: "top" a bar along the top, "side" a menu
	 * down the left (LOOK Part 3, core/templates/frame-side.tpl).
	 */
	public const ARRANGEMENTS = ['top', 'side'];

	/** How a theme may start (LOOK Part 6b, LOOK-Q22 A), the first the one a theme gets that says nothing. */
	public const STARTS = ['device', 'light', 'dark'];

	/** Three whole numbers, as module.json's versions (ModuleManifest::VERSION). */
	public const VERSION = '/\A(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\z/';

	/** A file under the theme's public folder: lower-case segments, inner dots allowed (bootstrap.min.css). */
	private const PATH = '~\A[a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*(?:/[a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*)*\z~';

	private const MAX_BYTES = 65536;

	private const MAX_FILES = 40;

	private const MAX_PATH = 200;

	/** The most settings "follows" names for one of the four. */
	private const MAX_FOLLOWS = 60;

	private const PICTURE_TYPES = ['png', 'jpg', 'jpeg', 'webp'];

	/**
	 * @param list<string> $styles  paths under public/themes/<name>/
	 * @param list<string> $scripts paths under public/themes/<name>/
	 * @param array<string, list<string>> $follows one of FourColors::NAMES => settings without "--bfm-"
	 * @param array{0:string, 1:string, 2:string, 3:string}|null $colors the theme's own four, in FourColors::NAMES's order
	 * @param array{0:int, 1:float}|null $paper which of the four (its place in FourColors::NAMES) tints the page, and how much
	 */
	private function __construct(
		public readonly string $name,
		public readonly string $title,
		public readonly string $version,
		public readonly string $description,
		public readonly string $author,
		public readonly string $licence,
		public readonly string $needs,
		public readonly array $styles,
		public readonly array $scripts,
		public readonly bool $dark,
		public readonly ?string $picture,
		public readonly string $arrangement,
		public readonly string $starts,
		public readonly array $follows,
		public readonly ?array $colors,
		public readonly ?array $paper,
	)
		{
		}

	/**
	 * The theme folder's theme.json, checked against the files beside it.
	 *
	 * @return array{manifest:?self, faults:list<string>}
	 */
	public static function load(string $basePath, string $name, string $coreVersion): array
		{
		$basePath = rtrim(str_replace('\\', '/', $basePath), '/');

		if (!TemplateName::isThemeName($name))
			{
			return self::refused('`' . self::shown($name) . '` is not a theme name: a lower-case letter, then lower-case letters, digits, _ and -, at most 50.');
			}

		$file = $basePath . '/themes/' . $name . '/' . self::FILE;

		if (!is_file($file))
			{
			return self::refused('The theme `' . $name . '` has no themes/' . $name . '/' . self::FILE . '.');
			}

		$size = filesize($file);

		if ($size === false || $size > self::MAX_BYTES)
			{
			return self::refused(self::FILE . ' is larger than 64 KB.');
			}

		$text = file_get_contents($file);

		if ($text === false)
			{
			return self::refused(self::FILE . ' could not be read.');
			}

		return self::read($text, $name, $basePath . '/public/themes/' . $name, $coreVersion);
		}

	/**
	 * theme.json's text, checked. $folder is the theme's folder name;
	 * $publicDir its public folder (where every file it names must be).
	 *
	 * @return array{manifest:?self, faults:list<string>}
	 */
	public static function read(string $text, string $folder, string $publicDir, string $coreVersion): array
		{
		if (strlen($text) > self::MAX_BYTES)
			{
			return self::refused(self::FILE . ' is larger than 64 KB.');
			}

		if (!mb_check_encoding($text, 'UTF-8'))
			{
			return self::refused(self::FILE . ' is not UTF-8 text.');
			}

		if (str_starts_with($text, "\u{FEFF}"))
			{
			$text = substr($text, 3);
			}

		try
			{
			$data = json_decode($text, false, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
			}
		catch (\JsonException $e)
			{
			return self::refused(self::FILE . ' is not valid JSON (' . $e->getMessage() . ').');
			}

		if (!$data instanceof \stdClass)
			{
			return self::refused(self::FILE . ' must be one object, { ... }, with the theme\'s fields.');
			}

		$data   = get_object_vars($data);
		$faults = [];

		foreach (array_keys($data) as $key)
			{
			if (!in_array((string) $key, self::FIELDS, true))
				{
				$faults[] = '`' . self::shown((string) $key) . '` is not a ' . self::FILE . ' field. The fields are: ' . implode(', ', self::FIELDS) . '.';
				}
			}

		// -------------------------------------------------------------- name
		$name = $data['name'] ?? null;

		if (!is_string($name) || !TemplateName::isThemeName($name))
			{
			$faults[] = '`name` must be a lower-case letter, then lower-case letters, digits, _ and -, at most 50 (default).';
			}
		elseif ($name !== $folder)
			{
			$faults[] = '`name` is `' . $name . '`, and the theme\'s folder is named `' . self::shown($folder) . '`. They must be the same.';
			}

		// ------------------------------------------------------- plain text
		$limits = ['title' => 80, 'description' => 500, 'author' => 200, 'licence' => 100];

		foreach ($limits as $field => $max)
			{
			if (!self::isText($data[$field] ?? null, $max))
				{
				$faults[] = '`' . $field . '` must be text of 1 to ' . $max . ' characters, with no line breaks or other control characters,'
					. ' and no spaces at either end.';
				}
			}

		// --------------------------------------------------- version, needs
		$version = $data['version'] ?? null;

		if (!is_string($version) || preg_match(self::VERSION, $version) !== 1)
			{
			$faults[] = '`version` must be this theme\'s version, as three whole numbers: "1.0.0".';
			}

		$needs = $data['needs'] ?? null;

		if (!is_string($needs) || preg_match(self::VERSION, $needs) !== 1)
			{
			$faults[] = '`needs` must be the oldest BlueFusionMetrics this theme runs on, as three whole numbers: "' . $coreVersion . '".';
			}
		elseif (self::compare($needs, $coreVersion) > 0)
			{
			$faults[] = 'It needs BlueFusionMetrics ' . $needs . ' or later; this site is ' . $coreVersion . '.';
			}

		// ------------------------------------------------- styles, scripts
		$lists = [];

		foreach (['styles' => ['css', true], 'scripts' => ['js', false]] as $field => [$ext, $required])
			{
			$lists[$field] = [];

			if (!array_key_exists($field, $data))
				{
				if ($required)
					{
					$faults[] = '`styles` must list the theme\'s stylesheets in the order they load, at least one: ["css/colors.css"].';
					}

				continue;
				}

			$raw = $data[$field];

			if (!is_array($raw) || ($required && $raw === []) || count($raw) > self::MAX_FILES)
				{
				$faults[] = '`' . $field . '` must be a list of ' . ($required ? '1' : '0') . ' to ' . self::MAX_FILES . ' .' . $ext
					. ' files in the theme\'s public folder, in the order they load: ["' . $ext . '/one.' . $ext . '"].';
				continue;
				}

			foreach (array_values($raw) as $n => $path)
				{
				$fault = self::pathFault($path, [$ext], $publicDir);

				if ($fault !== null)
					{
					$faults[] = '`' . $field . '` entry ' . ($n + 1) . ' ' . $fault;
					}
				elseif (in_array($path, $lists[$field], true))
					{
					$faults[] = '`' . $field . '` names ' . $path . ' twice.';
					}
				else
					{
					$lists[$field][] = $path;
					}
				}
			}

		// -------------------------------------------------------------- dark
		$dark = $data['dark'] ?? null;

		if (!is_bool($dark))
			{
			$faults[] = '`dark` must be true or false: whether the theme\'s settings have a dark block.';
			}

		// ------------------------------------------------------------ starts
		$starts = array_key_exists('starts', $data) ? $data['starts'] : self::STARTS[0];

		if (!is_string($starts) || !in_array($starts, self::STARTS, true))
			{
			$faults[] = '`starts` must be one of "' . implode('", "', self::STARTS) . '": how the theme looks for anyone who has not chosen Light or dark.';
			}
		elseif ($starts === 'dark' && $dark === false)
			{
			$faults[] = '`starts` is "dark", and `dark` is false: a theme starts dark only when its settings have a dark block.';
			}

		// ----------------------------------------------------------- picture
		$picture = $data['picture'] ?? null;

		if ($picture !== null)
			{
			$fault = self::pathFault($picture, self::PICTURE_TYPES, $publicDir);

			if ($fault !== null)
				{
				$faults[] = '`picture` ' . $fault;
				}
			}

		// ------------------------------------------------------- arrangement
		$arrangement = array_key_exists('arrangement', $data) ? $data['arrangement'] : self::ARRANGEMENTS[0];

		if (!is_string($arrangement) || !in_array($arrangement, self::ARRANGEMENTS, true))
			{
			$faults[] = '`arrangement` must be one of the arrangements this version has: "' . implode('", "', self::ARRANGEMENTS) . '".';
			}

		// ----------------------------------------------------------- follows
		$follows = [];
		$raw     = array_key_exists('follows', $data) ? $data['follows'] : new \stdClass();
		$said    = '`follows` must be an object naming, for any of "' . implode('", "', FourColors::NAMES) . '", the theme\'s own color settings'
			. ' that go with that color, without "--bfm-", each once: {"buttons": ["own-pill"]}.';

		if (!$raw instanceof \stdClass)
			{
			$faults[] = $said;
			}
		else
			{
			$seen = [];

			foreach (get_object_vars($raw) as $which => $names)
				{
				$ok = in_array((string) $which, FourColors::NAMES, true) && is_array($names) && count($names) <= self::MAX_FOLLOWS;

				foreach ($ok ? $names : [] as $n)
					{
					$ok = $ok && is_string($n) && strlen($n) <= 60 && preg_match('/\Aown(?:-[a-z0-9]+)+\z/', $n) === 1 && !isset($seen[$n]);

					if ($ok)
						{
						$seen[$n] = true;
						}
					}

				if (!$ok)
					{
					$faults[] = $said;

					break;
					}

				$follows[(string) $which] = array_values($names);
				}
			}

		// ------------------------------------------------------------ colors
		$colors = null;

		if (array_key_exists('colors', $data))
			{
			$raw    = $data['colors'] instanceof \stdClass ? get_object_vars($data['colors']) : [];
			$colors = count($raw) === count(FourColors::NAMES) && array_diff(FourColors::NAMES, array_keys($raw)) === [] ? FourColors::normalize($raw) : null;

			if ($colors === null)
				{
				$faults[] = '`colors` must be an object giving each of "' . implode('", "', FourColors::NAMES) . '" a color written #rrggbb: the four the theme was drawn in.';
				}
			}

		// ------------------------------------------------------------- paper
		$paper = null;

		if (array_key_exists('paper', $data))
			{
			$raw   = $data['paper'] instanceof \stdClass ? get_object_vars($data['paper']) : [];
			$which = array_search((string) array_key_first($raw), FourColors::NAMES, true);
			$much  = reset($raw);

			if (count($raw) === 1 && $which !== false && (is_int($much) || is_float($much)) && $much > 0 && $much <= 1)
				{
				$paper = [$which, (float) $much];
				}
			else
				{
				$faults[] = '`paper` must be an object naming one of "' . implode('", "', FourColors::NAMES) . '", the color that tints the page,'
					. ' and how strongly, a number more than 0 and at most 1: {"menu": 0.4}.';
				}
			}

		if ($faults !== [])
			{
			return ['manifest' => null, 'faults' => $faults];
			}

		return ['manifest' => new self(
			$name,
			(string) $data['title'],
			$version,
			(string) $data['description'],
			(string) $data['author'],
			(string) $data['licence'],
			$needs,
			$lists['styles'],
			$lists['scripts'],
			$dark,
			is_string($picture) ? $picture : null,
			(string) $arrangement,
			(string) $starts,
			$follows,
			$colors,
			$paper,
		), 'faults' => []];
		}

	/**
	 * Two versions in three numbers: -1, 0 or 1, number by number.
	 */
	public static function compare(string $a, string $b): int
		{
		return array_map('intval', explode('.', $a)) <=> array_map('intval', explode('.', $b));
		}

	/**
	 * Why $path is not a usable file of one of $types in $publicDir, as the
	 * end of a sentence ("must be ..."), or null.
	 *
	 * @param list<string> $types extensions, lower-case
	 */
	private static function pathFault(mixed $path, array $types, string $publicDir): ?string
		{
		$want = 'must be a path inside the theme\'s public folder (public/themes/<name>/), in lower-case letters, digits, _ - and dots,'
			. ' with / between folders, ending in .' . implode(' or .', $types);

		if (!is_string($path) || $path === '' || strlen($path) > self::MAX_PATH || preg_match(self::PATH, $path) !== 1)
			{
			return $want . (is_string($path) ? ' (it is `' . self::shown($path) . '`).' : '.');
			}

		$ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

		if (!in_array($ext, $types, true))
			{
			return $want . ' (it is ' . $path . ').';
			}

		$root = realpath($publicDir);
		$real = realpath($publicDir . '/' . $path);

		if ($root === false || $real === false || !is_file($real))
			{
			return 'is ' . $path . ', which is not in the theme\'s public folder.';
			}

		if (!str_starts_with($real, rtrim($root, '\\/') . DIRECTORY_SEPARATOR))
			{
			return 'is ' . $path . ', which leads outside the theme\'s public folder.';
			}

		return null;
		}

	private static function isText(mixed $value, int $max): bool
		{
		return is_string($value)
			&& $value !== ''
			&& mb_check_encoding($value, 'UTF-8')
			&& mb_strlen($value) <= $max
			&& trim($value) === $value
			&& preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
		}

	private static function shown(string $text): string
		{
		$text = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $text);

		return mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . '...' : $text;
		}

	/** @return array{manifest:null, faults:list<string>} */
	private static function refused(string $fault): array
		{
		return ['manifest' => null, 'faults' => [$fault]];
		}
	}
