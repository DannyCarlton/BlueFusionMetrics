<?php
declare(strict_types=1);

/**
 * Brings a ProjectPier site's work into an account here (E1, E1-BUILDPLAN.md;
 * E1-QUESTIONS-PROPOSED.md, all A). Two steps (Q2 A):
 *
 *   --check   reads the whole ProjectPier database and writes a report of
 *             what an import would make, leave out and why; writes nothing
 *             to the site. The report goes in storage/imports/.
 *   --import  does it, acting as the account's first Owner (Q3 A). Runs
 *             only on a --check of the same database for the same account
 *             within the last day, with the database unchanged since and
 *             nothing stopping it, and refuses while the account holds
 *             projects from an earlier import of the database (Q13 A).
 *             People first, in a transaction of their own; then one
 *             transaction a project: a project that fails is rolled back,
 *             named, and the run goes on (E1 Part 3: people and projects;
 *             Parts 4 to 7 add what is inside them). Ends by building
 *             the account's search list (Part 8). The summary it prints is
 *             also at the top of storage/imports/projectpier-<UTC time>-
 *             import/import.md.
 *
 *   php bin/projectpier-import.php --check|--import --account=<number or slug>
 *       [--me=<ProjectPier login>] [--settings=<file>] [--host=] [--port=]
 *       [--database=] [--user=] [--password=] [--prefix=] [--upload=<folder>]
 *
 * --me (Danny 12-07, E1 decisions item 1 A) names the ProjectPier user who
 * is the person running the import, the account's first Owner: that user's
 * memberships, roles and everything they wrote become the Owner's, and no
 * second person is made for them. Give the same --me to --check and to
 * --import.
 *
 * The ProjectPier database is read with its own connection and account
 * (never written). Its settings may be given on the command line or in a
 * small settings file (the safer place for a password: a command line can
 * be seen by other people on the server), one per line:
 *
 *   host = 127.0.0.1
 *   port = 3306
 *   database = projectpier
 *   user = pp_reader
 *   password = ...
 *   prefix = pp_
 *   upload = /path/to/a/copy/of/projectpier/upload
 *
 * Command-line values win over the file's. upload is needed when ProjectPier
 * kept its files on disk ("fs" storage), not when it kept them in the database.
 * Without --account, the site's only account (several: name one).
 *
 * Exit: 0 the check is done and nothing stops an import, or the import is
 * done with every project made and the search list built; 1 the database
 * could not be read, something stops an import (the report says what), a
 * project was not made, or the search list could not be built (the import
 * stands: run bin/search-reindex.php for the account); 2 usage.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("projectpier-import is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Import\ProjectPier\CheckRecord;
use Bfm\Core\Import\ProjectPier\FileMaker;
use Bfm\Core\Import\ProjectPier\Importer;
use Bfm\Core\Import\ProjectPier\ImportRecord;
use Bfm\Core\Import\ProjectPier\Planner;
use Bfm\Core\Import\ProjectPier\Report;
use Bfm\Core\Import\ProjectPier\SearchRebuild;
use Bfm\Core\Import\ProjectPier\SiteFacts;
use Bfm\Core\Import\ProjectPier\Source;
use Bfm\Core\Import\ProjectPier\SourceRefused;

$usage = "Usage: php bin/projectpier-import.php --check|--import [--account=<number or slug>] [--me=<ProjectPier login>] [--settings=<file>]\n"
	. "         [--host=] [--port=] [--database=] [--user=] [--password=] [--prefix=] [--upload=<folder>]\n";

$keys = ['host', 'port', 'database', 'user', 'password', 'prefix', 'upload'];

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, array_merge($keys, ['check', 'import', 'account', 'me', 'settings', 'help']), true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']))
	{
	echo $usage;
	exit(0);
	}

if ($words !== [] || isset($opts['check']) === isset($opts['import']) || ($opts['check'] ?? '') !== '' || ($opts['import'] ?? '') !== '')
	{
	fwrite(STDERR, "Give --check or --import (one of them).\n" . $usage);
	exit(2);
	}

$settings = [];

if (isset($opts['settings']))
	{
	if (!is_file($opts['settings']) || !is_readable($opts['settings']))
		{
		fwrite(STDERR, "The settings file {$opts['settings']} is not there or cannot be read.\n");
		exit(2);
		}

	$ini = parse_ini_file($opts['settings'], false, INI_SCANNER_RAW);

	if ($ini === false)
		{
		fwrite(STDERR, "The settings file {$opts['settings']} cannot be read as name = value lines.\n");
		exit(2);
		}

	foreach ($ini as $k => $v)
		{
		if (!in_array($k, $keys, true))
			{
			fwrite(STDERR, "The settings file names \"{$k}\", which is not one of: " . implode(', ', $keys) . ".\n");
			exit(2);
			}

		$settings[$k] = trim((string) $v);
		}
	}

foreach ($keys as $k)
	{
	if (isset($opts[$k]))
		{
		$settings[$k] = $opts[$k];
		}
	}

if (isset($opts['me']) && trim($opts['me']) === '')
	{
	fwrite(STDERR, "--me needs a ProjectPier login: --me=<login>.\n" . $usage);
	exit(2);
	}

if (($settings['database'] ?? '') === '')
	{
	fwrite(STDERR, "Name the ProjectPier database (--database= or database = in the settings file).\n" . $usage);
	exit(2);
	}

if (isset($settings['port']) && !ctype_digit((string) $settings['port']))
	{
	fwrite(STDERR, "The port is a number.\n");
	exit(2);
	}

try
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);
	$site = $c->get(\PDO::class);
	}
catch (\Throwable $e)
	{
	fwrite(STDERR, 'Cannot reach this site\'s database: ' . $e->getMessage() . "\n");
	exit(1);
	}

$siteDb = (array) (bfm_config()['db'] ?? []);

if (($settings['prefix'] ?? '') === '' && strcasecmp((string) $settings['database'], (string) ($siteDb['database'] ?? '')) === 0)
	{
	fwrite(STDERR, "That is this site's own database, with no table prefix: name ProjectPier's database and its prefix.\n");
	exit(1);
	}

$which = $opts['account'] ?? null;

if ($which === null)
	{
	$all = $site->query('SELECT id, slug FROM accounts ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);

	if (count($all) !== 1)
		{
		fwrite(STDERR, count($all) === 0 ? "There are no accounts. Run the installer first.\n"
			: "This site has several accounts; name one with --account=<number or slug>:\n  "
			. implode("\n  ", array_map(static fn (array $a): string => $a['id'] . '  ' . $a['slug'], $all)) . "\n");
		exit(2);
		}

	$which = (string) $all[0]['id'];
	}

$started = microtime(true);
$now     = gmdate('Y-m-d H:i:s');
$imports = $basePath . '/storage/imports';

try
	{
	$source = Source::open($settings);
	$facts  = SiteFacts::read($site, (string) $which, (string) (bfm_config()['app']['url'] ?? ''));
	$tenant = new TenantContext();
	$tenant->bind($facts->account['id']);
	// The site's upload checks for this account (E1 Part 6): the plan judges
	// every file version as an upload, so --check and --import agree.
	$files  = FileMaker::open($site, $tenant);
	$plan   = (new Planner($source, $facts, $now, $files, isset($opts['me']) ? trim($opts['me']) : null))->build();

	if (isset($opts['import']))
		{
		$record = CheckRecord::newest($imports, $source->identity(), $facts->account['id']);

		if ($record === null)
			{
			fwrite(STDERR, 'No --check of ' . $source->identity()['database'] . ' (prefix "' . $source->identity()['prefix'] . '") for account '
				. $facts->account['id'] . ' was found in ' . $imports . ". Run --check first and read its report.\nNothing was written.\n");
			exit(1);
			}

		$problems = array_merge($record->problems($plan, $source->fingerprint(), $now), $plan->stops);

		if ($problems !== [])
			{
			foreach (array_unique($problems) as $pr)
				{
				fwrite(STDERR, 'REFUSED: ' . $pr . "\n");
				}

			fwrite(STDERR, "Nothing was written.\n");
			exit(1);
			}
		}
	else
		{
		$dir = Report::write($plan, $source, $imports);
		}
	}
catch (SourceRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\nNothing was written.\n");
	exit(1);
	}

if (isset($opts['import']))
	{
	try
		{
		$result = (new Importer($site, $tenant, $plan, $facts, $source, $files))->run();
		}
	catch (\Throwable $e)
		{
		fwrite(STDERR, 'The people could not be made, so nothing was written: ' . $e->getMessage() . "\n");
		exit(1);
		}

	// Every --import ends by building the account's search list (E1 rules;
	// C7 P-9 A): the import writes one log line a project, not one a thing,
	// so the log sweep alone would never find what it made. The same work
	// as bin/search-reindex.php for this account; BFM Cron's sweep waits on
	// the account's lock meanwhile.
	$search = SearchRebuild::account($c, (int) $facts->account['id']);

	$dir = ImportRecord::write($plan, $result, $record, $imports, $now, microtime(true) - $started, $search);

	foreach (ImportRecord::summary($plan, $result, $search) as $line)
		{
		echo $line . "\n";
		}

	printf("What was done: %s/import.md (%.1f s)\n", $dir, microtime(true) - $started);
	exit($result['failed'] === [] && $search['error'] === '' ? 0 : 1);
	}

$made = $plan->madeCounts();
$a    = $plan->about;

printf("Checked ProjectPier %s (prefix \"%s\", version %s, files %s) for account %d, %s. Nothing was written to the site.\n",
	$a['source']['database'], $a['source']['prefix'], strtok($a['version'], ' '), $a['storage'] === 'fs' ? 'on disk' : 'in the database',
	$a['account']['id'], $a['account']['name']);
printf("Would make: %d projects (%d of them parents made from \"::\" names), %d items, %d discussions, %d comments, %d folders, %d files (%d versions), %d tags.\n",
	count($plan->projects), $made['group project'] ?? 0, $made['item'] ?? 0, $made['discussion'] ?? 0, $made['comment'] ?? 0,
	$made['folder'] ?? 0, $made['file'] ?? 0, $made['version'] ?? 0, $made['tag'] ?? 0);
$of = ['ticket:' => 0, 'wikipage:' => 0, 'link:' => 0];

foreach (array_keys($plan->things) as $k)
	{
	foreach (array_keys($of) as $start)
		{
		$of[$start] += str_starts_with($k, $start) ? 1 : 0;
		}
	}

printf("Of these: %d tickets (items under \"Tickets\"), %d wiki pages (Markdown files in \"Wiki\"), %d links (comments on one \"Links\" discussion).\n",
	$of['ticket:'], $of['wikipage:'], $of['link:']);

if ($plan->refused !== [])
	{
	printf("File versions this site would refuse: %d (refused.csv; their content is kept in the report's folder, refused/).\n", count($plan->refused));
	}

$meCount = count(array_filter($plan->people, static fn (array $p): bool => !empty($p['me'])));
printf("People: %d (%s%d matched by email, %d to be made as invited). Left out: %d. Orphans: %d. Marked private in ProjectPier, imported like the rest: %d.\n",
	count($plan->people), $meCount > 0 ? '1 is you (--me), ' : '', count(array_filter($plan->people, static fn (array $p): bool => $p['action'] === 'join' && empty($p['me']))),
	count(array_filter($plan->people, static fn (array $p): bool => $p['action'] === 'make')), count($plan->leftOut), count($plan->orphans), count($plan->private));

echo Report::meLine($plan) . "\n";

foreach ($plan->stops as $s)
	{
	echo 'STOPS THE IMPORT: ' . $s . "\n";
	}

printf("The report: %s/report.md (%.1f s)\n", $dir, microtime(true) - $started);
exit($plan->stops === [] ? 0 : 1);
