<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * Rule 10 of bin/template-check.php: the site's words written as plain text
 * (M1 Part 14 step 24d; M1-P14-QUESTIONS-PROPOSED.md, Answers: P14-Q3, Q9,
 * Q10 A). Failing the check since step 24g: each file with a finding is a
 * problem, and template-check exits 1.
 *
 * The seven words (Core\Words\Words::KEYS: project, item, member,
 * discussion, file, folder, comment), singular or plural, any case, as whole
 * words, are what an account can rename. Written as plain text, a renamed
 * word does not follow; so each must come from bfm_label(), or the line says
 * why the ordinary English word is meant.
 *
 * ---------------------------------------------------------------------------
 * IN A TEMPLATE (P14-Q9 A)
 * ---------------------------------------------------------------------------
 *   text     a word in text a person reads: between tags, and in the values
 *            of title, alt, placeholder and aria-label, and a button's value
 *            (<button value>, <input type=submit|button|reset value>);
 *            outside {{ }}, {!! !!}, {{-- --}}, directives and their
 *            arguments, <!-- -->, <script>, <style> and <?php ?>.
 *            A line where the ordinary word is meant takes
 *            {{-- word: why --}}.
 *   article  "a" or "an" directly before a word call (P14-Q3 A: no sentence
 *            puts one there; "an" before "Assignment" is a guess).
 *   plural   a word call followed by a bare "s" ({{ bfm_label('project') }}s,
 *            or bfm_label(...) . 's' inside {{ }}): the plural is stored.
 *   lower    strtolower(), mb_strtolower() or lcfirst() around a word call:
 *            it spoils "UK office" (P14-Q2 A: bfm_label(key, plural, true)).
 *
 * ---------------------------------------------------------------------------
 * IN PHP (P14-Q10 A)
 * ---------------------------------------------------------------------------
 *   text     a quoted string (single, double, or the text of a string with
 *            variables in it) holding a word and a space. SQL is skipped by
 *            its first word, written in capitals (SELECT, JOIN, WHERE, ...).
 *            A line where the ordinary word is meant takes // word: why
 *            (or a block comment, word: why).
 *   article, plural, lower   as in a template, in PHP's form:
 *            'inside a ' . bfm_label(...), bfm_label(...) . 's',
 *            strtolower(bfm_label(...)); and "a" or "an" before a
 *            placeholder.
 *   A placeholder in a sentence pattern ({project}, {items}: one of the
 *   words in braces, lower case) is filled with the word when the line is
 *   drawn (Words::fill, step 24g), so it is not a finding.
 * Only the files PHP_FOLDERS and PHP_FILES name, which build text a person
 * reads (P14-Q8 A). Not listed, by Q8 A: the installer, migrations, BFM
 * Cron's housekeeping, stores (SQL), file reading and storage, and the
 * module upload check (ModuleCheck, ModuleManifest, ModuleFolder, ModuleZip:
 * its faults are for the module's author). A new file that builds readable
 * text must be added here, or it is not checked; a page file is checked by
 * being in core/pages.
 *
 * ---------------------------------------------------------------------------
 * ALSO IN THE RULE (P14-Q13 A, P14-Q14 A, Danny 2026-11-05 08:39)
 * ---------------------------------------------------------------------------
 *   quoted   (templates) a quoted string inside {{ }}, a directive's
 *            arguments or <?php ?> holding a word: printed text that Q9's
 *            "outside {{ }}" left out; {{-- word: why --}} as for text.
 *   single   (PHP) a string that is one of the words alone, capitalised
 *            ('Files'), or either side of a ternary ($n === 1 ? 'file' :
 *            'files'): a label or a count's noun that Q10's "and a space"
 *            left out; // word: why as for text.
 * template-check --words=measure lists these two kinds alone.
 *
 * Every problem: ['line' => int, 'kind' => one of the consts, 'word' => the
 * word as written ('' for article, plural, lower)].
 */
final class WordCheck
	{
	public const TEXT    = 'text';
	public const ARTICLE = 'article';
	public const PLURAL  = 'plural';
	public const LOWER   = 'lower';
	public const QUOTED  = 'quoted';
	public const SINGLE  = 'single';

	/** The kinds rule 10 reports (QUOTED and SINGLE since P14-Q13 and Q14 A). */
	public const RULE = [self::TEXT, self::ARTICLE, self::PLURAL, self::LOWER, self::QUOTED, self::SINGLE];

	/** Every PHP file under these folders (relative to the package) is checked. */
	public const PHP_FOLDERS = ['core/pages'];

	/** And these files: each builds text a person reads (P14-Q8 A). */
	public const PHP_FILES = [
		// Sign-in, contact address, passwords: messages and mail.
		'core/Auth/AccountService.php',
		'core/Auth/ContactMail.php',
		'core/Auth/ContactService.php',
		'core/Auth/LoginService.php',
		'core/Auth/NewBrowserCheck.php',
		'core/Auth/PasswordPolicy.php',
		'core/Auth/PasswordResetService.php',
		'core/Auth/SecurityNotices.php',
		'core/Auth/Passkey/PasskeyService.php',
		// Form errors and notices of the things people make.
		'core/Comments/CommentKinds.php',
		'core/Comments/CommentService.php',
		'core/Discussions/DiscussionService.php',
		'core/Error/ErrorPage.php',
		'core/Files/ContentCheck.php',
		'core/Files/FileIntake.php',
		'core/Files/FileKindRules.php',
		'core/Files/FileKinds.php',
		'core/Files/FileLimits.php',
		'core/Files/FileLinkService.php',
		'core/Files/FileService.php',
		'core/Files/FileSettingsService.php',
		'core/Files/kinds.php',
		'core/Items/ItemService.php',
		'core/People/InvitationService.php',
		'core/People/PeopleService.php',
		'core/People/PersonPages.php',
		'core/Projects/MembershipService.php',
		'core/Projects/Presets.php',
		'core/Projects/ProjectService.php',
		'core/Settings/AccountSettingsService.php',
		'core/Settings/Settings.php',
		'core/Settings/SettingsService.php',
		'core/Settings/SiteAdminService.php',
		'core/Tags/TagName.php',
		'core/Tags/TagService.php',
		'core/Words/WordsService.php',
		// Roles and the why page.
		'core/Permissions/AccessReport.php',
		'core/Permissions/ActingForService.php',
		// The why page's steps (step 24h: missed by 24d's list, found on the real page by AX's renamed case).
		'core/Permissions/PermissionEngine.php',
		'core/Permissions/RoleService.php',
		'core/Permissions/StartingRoles.php',
		'core/Permissions/core-permissions.php',
		// Feed and Site log lines, notification lines and mail.
		'core/Log/FeedService.php',
		'core/Log/LogReader.php',
		'core/Log/action-list.php',
		'core/Notify/DueJob.php',
		'core/Notify/NotificationService.php',
		'core/Notify/NotifyKinds.php',
		'core/Notify/NotifyLines.php',
		'core/Notify/NotifyMail.php',
		'core/Notify/kind-list.php',
		// Search results.
		'core/Search/CoreSearchKinds.php',
		'core/Search/ModuleSearchKinds.php',
		'core/Search/SearchExcerpt.php',
		'core/Search/SearchService.php',
		// Module things as people meet them (not the upload check).
		'core/Modules/ModuleAdminService.php',
		'core/Modules/BundleContentWriter.php',
		'core/Modules/ModuleBin.php',
		'core/Modules/ModuleForms.php',
		// Part 17 step 27d2: the backup removal keeps, and why it cannot be written.
		'core/Modules/ModuleBackups.php',
		// Part 17 step 27d: why "Remove from the site" cannot run, and what it removes.
		'core/Modules/ModuleRemover.php',
		'core/Modules/ModuleRowWho.php',
		'core/Modules/ModuleSettingsService.php',
		'core/Modules/ModuleSuggestedRoles.php',
		'core/Modules/ModuleThing.php',
		'core/Modules/ModuleWhy.php',
	];

	/** A string whose first word is one of these, in capitals, is SQL. */
	private const SQL_FIRST = [
		'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WHERE', 'FROM', 'JOIN', 'LEFT', 'RIGHT', 'INNER', 'OUTER',
		'CROSS', 'STRAIGHT_JOIN', 'ON', 'AND', 'OR', 'NOT', 'SET', 'VALUES', 'VALUE', 'ORDER', 'GROUP', 'HAVING', 'LIMIT',
		'OFFSET', 'UNION', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'AS', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'IN', 'IS',
		'NULL', 'EXISTS', 'WITH', 'INTO', 'DISTINCT', 'COUNT', 'SUM', 'MAX', 'MIN', 'COALESCE', 'IF', 'IFNULL', 'GREATEST',
		'LEAST', 'LOCK', 'UNLOCK', 'SHOW', 'LIKE', 'BETWEEN', 'USING', 'ASC', 'DESC', 'FOR', 'PRIMARY', 'KEY', 'INDEX',
		'UNIQUE', 'CONSTRAINT', 'FOREIGN', 'REFERENCES', 'DEFAULT', 'DUPLICATE',
	];

	/** One of the words, whole, in bytes (no /u: masked text need not be valid UTF-8). */
	private const WORD = '~(?<![A-Za-z0-9_\x80-\xFF])(project|item|member|discussion|file|folder|comment)(s?)(?![A-Za-z0-9_\x80-\xFF])~i';

	/** Functions that change a word's case. */
	private const CASE_FUNCTIONS = ['strtolower', 'mb_strtolower', 'lcfirst'];

	/** Where a masked expression or directive stood: not a letter, not a space. */
	private const HOLE = "\x01";

	// ------------------------------------------------------------ templates

	/**
	 * @return list<array{line:int, kind:string, word:string}>
	 */
	public static function template(string $source): array
		{
		$lines   = explode("\n", $source);
		$reason  = static fn (int $line): bool => preg_match('~\{\{--\s*word:\s*(?!--\}\})\S~', $lines[$line - 1] ?? '') === 1;
		$out     = [];
		$calls   = [];   // [start, end] of {{ }} / {!! !!} holding a word call
		$m       = self::maskPhp($source);

		// PHP blocks: their quoted text is measured, their calls are the rule's.
		foreach (self::php($source) as $p)
			{
			$out[] = self::fromCode($p);
			}

		// Comments, expressions, directives: one pass, as the compiler reads them.
		$len = strlen($m);
		$i   = 0;

		while ($i < $len)
			{
			$c = $m[$i];

			if ($c === '{' && substr($m, $i, 4) === '{{--')
				{
				$end = strpos($m, '--}}', $i + 4);
				$end = $end === false ? $len : $end + 4;
				$m   = self::blank($m, $i, $end, ' ');
				$i   = $end;
				continue;
				}

			if ($c === '{' && (substr($m, $i, 2) === '{{' || substr($m, $i, 3) === '{!!'))
				{
				$raw   = substr($m, $i, 3) === '{!!';
				$open  = $raw ? 3 : 2;
				$close = self::findClose($m, $i + $open, $raw ? '!!}' : '}}');
				$end   = $close === null ? $len : $close + $open;
				$inner = substr($source, $i + $open, ($close ?? $len) - $i - $open);
				$line  = self::lineOf($source, $i);

				foreach (self::php('<?php ' . $inner . ';') as $p)
					{
					$p['line'] += $line - 1;
					$out[]      = self::fromCode($p);
					}

				if (str_contains($inner, 'bfm_label('))
					{
					$calls[] = [$i, $end, $line];
					}

				$m = self::blank($m, $i, $end, self::HOLE);
				$i = $end;
				continue;
				}

			if ($c === '@')
				{
				if (substr($m, $i, 3) === '@{{')
					{
					$close = self::findClose($m, $i + 3, '}}');
					$end   = $close === null ? $len : $close + 2;
					$m     = self::blank($m, $i, $end, self::HOLE);
					$i     = $end;
					continue;
					}

				if (substr($m, $i, 2) === '@@')
					{
					$i += 2;
					continue;
					}

				$end = self::directive($m, $i);

				if ($end !== null)
					{
					$open = strpos($m, '(', $i);

					if ($open !== false && $open < $end)
						{
						$line = self::lineOf($source, $i);

						foreach (self::php('<?php f(' . substr($source, $open + 1, $end - $open - 2) . ');') as $p)
							{
							$p['line'] += $line - 1;
							$out[]      = self::fromCode($p);
							}
						}

					$m = self::blank($m, $i, $end, self::HOLE);
					$i = $end;
					continue;
					}
				}

			$i++;
			}

		// Markup that is never read: HTML comments, scripts, styles.
		$m = (string) preg_replace_callback('~<!--.*?-->~s', static fn (array $x): string => self::spaces($x[0], ' '), $m);
		$m = (string) preg_replace_callback('~<(script|style)\b.*?</\1\s*>~is', static fn (array $x): string => self::spaces($x[0], self::HOLE), $m);

		// Tags: only the values a person reads are kept.
		$m = (string) preg_replace_callback('~<(/?)([A-Za-z][A-Za-z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~s', static fn (array $x): string => self::maskTag($x), $m);

		// The words left are text a person reads.
		if (preg_match_all(self::WORD, $m, $hits, PREG_OFFSET_CAPTURE) > 0)
			{
			foreach ($hits[0] as [$word, $at])
				{
				$line = self::lineOf($source, $at);

				if (!$reason($line))
					{
					$out[] = ['line' => $line, 'kind' => self::TEXT, 'word' => substr($source, $at, strlen($word))];
					}
				}
			}

		// Around each word call, as printed.
		foreach ($calls as [$start, $end, $line])
			{
			$before = substr($m, max(0, $start - 60), $start - max(0, $start - 60));

			if (preg_match('~(?<![A-Za-z0-9_\x80-\xFF])(an?)[ \t\r\n]+$~i', $before) === 1)
				{
				$out[] = ['line' => $line, 'kind' => self::ARTICLE, 'word' => ''];
				}

			if (($source[$end] ?? '') === 's' && preg_match('~[A-Za-z0-9_\x80-\xFF]~', $source[$end + 1] ?? ' ') !== 1)
				{
				$out[] = ['line' => self::lineOf($source, $end), 'kind' => self::PLURAL, 'word' => ''];
				}
			}

		// A reason on the line covers every finding on it.
		$out = array_values(array_filter($out, static fn (array $p): bool => !$reason($p['line'])));

		return self::sorted($out);
		}

	// ------------------------------------------------------------------ PHP

	/**
	 * @return list<array{line:int, kind:string, word:string}>
	 */
	public static function php(string $source): array
		{
		$lines  = explode("\n", $source);
		$reason = static fn (int $line): bool => preg_match('~//\s*word:\s*\S|/\*\s*word:\s*(?!\*/)\S~', $lines[$line - 1] ?? '') === 1;
		$tokens = token_get_all($source);
		$n      = count($tokens);
		$out    = [];

		for ($i = 0; $i < $n; $i++)
			{
			$t = $tokens[$i];

			if (!is_array($t))
				{
				continue;
				}

			[$id, $text, $line] = $t;

			if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE)
				{
				$quoted = $id === T_CONSTANT_ENCAPSED_STRING;
				$body   = $quoted ? substr($text, 1, -1) : $text;
				$shift  = $quoted ? 1 : 0;

				if (preg_match('~(?<![A-Za-z0-9_])an?\s+$~i', $body) === 1 && self::callAfter($tokens, $i))
					{
					$out[] = ['line' => $line + substr_count($text, "\n"), 'kind' => self::ARTICLE, 'word' => ''];
					}

				if (self::isSql($body))
					{
					continue;
					}

				// A placeholder ({project}, {items}) is filled with the word when drawn (Words::fill,
				// step 24g): not a finding, but "a" or "an" before one is (P14-Q3 A).
				if (preg_match('~(?<![A-Za-z0-9_])an?\s+\{(?:project|item|member|discussion|file|folder|comment)s?\}~i', $body) === 1)
					{
					$out[] = ['line' => $line, 'kind' => self::ARTICLE, 'word' => ''];
					}

				$body = (string) preg_replace_callback(
					'~\{(?:project|item|member|discussion|file|folder|comment)s?\}~',
					static fn (array $x): string => str_repeat(self::HOLE, strlen($x[0])),
					$body,
					);

				// A label ('Files'), or a branch of a count's ternary ($n === 1 ? 'file' : 'files');
				// not a case label (case 'file':), which only a following ":" would show.
				$prev = self::prev($tokens, $i);

				if (preg_match('~\A(Project|Item|Member|Discussion|File|Folder|Comment)s?\z~', $body) === 1
					|| (preg_match('~\A(project|item|member|discussion|file|folder|comment)s?\z~', $body) === 1
						&& $prev !== null && in_array($tokens[$prev], ['?', ':'], true)))
					{
					$out[] = ['line' => $line, 'kind' => self::SINGLE, 'word' => $body];
					continue;
					}

				if (!str_contains($body, ' ') || preg_match_all(self::WORD, $body, $hits, PREG_OFFSET_CAPTURE) < 1)
					{
					continue;
					}

				foreach ($hits[0] as [$word, $at])
					{
					$out[] = ['line' => $line + substr_count($text, "\n", 0, $at + $shift), 'kind' => self::TEXT, 'word' => $word];
					}

				continue;
				}

			if (($id !== T_STRING && $id !== T_NAME_FULLY_QUALIFIED) || strtolower(ltrim($text, '\\')) !== 'bfm_label')
				{
				continue;
				}

			$open = self::next($tokens, $i);

			if ($open === null || $tokens[$open] !== '(')
				{
				continue;
				}

			// strtolower(bfm_label(...))
			$prev = self::prev($tokens, $i);
			$fn   = $prev !== null && $tokens[$prev] === '(' ? self::prev($tokens, $prev) : null;

			if ($fn !== null && is_array($tokens[$fn]) && in_array(strtolower(ltrim($tokens[$fn][1], '\\')), self::CASE_FUNCTIONS, true))
				{
				$out[] = ['line' => $line, 'kind' => self::LOWER, 'word' => ''];
				}

			// bfm_label(...) . 's'  (also through a closing wrapper's ")")
			$j = self::closeParen($tokens, $open);

			while ($j !== null && ($k = self::next($tokens, $j)) !== null && $tokens[$k] === ')')
				{
				$j = $k;
				}

			$dot = $j === null ? null : self::next($tokens, $j);
			$str = $dot !== null && $tokens[$dot] === '.' ? self::next($tokens, $dot) : null;

			if ($str !== null && is_array($tokens[$str]) && $tokens[$str][0] === T_CONSTANT_ENCAPSED_STRING
				&& preg_match('~\As(?![A-Za-z0-9_])~', substr($tokens[$str][1], 1, -1)) === 1)
				{
				$out[] = ['line' => $line, 'kind' => self::PLURAL, 'word' => ''];
				}
			}

		$out = array_values(array_filter($out, static fn (array $p): bool => !$reason($p['line'])));

		return self::sorted($out);
		}

	/**
	 * The PHP files the rule reads, relative to the package, and any listed
	 * file that is not there (a fault in PHP_FILES).
	 *
	 * @return array{files:list<string>, missing:list<string>}
	 */
	public static function phpFiles(string $base): array
		{
		$files   = [];
		$missing = [];

		foreach (self::PHP_FOLDERS as $folder)
			{
			$dir = $base . '/' . $folder;

			if (!is_dir($dir))
				{
				$missing[] = $folder . '/';
				continue;
				}

			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
				{
				/** @var \SplFileInfo $f */
				if ($f->isFile() && strtolower($f->getExtension()) === 'php')
					{
					$files[] = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($base))), '/');
					}
				}
			}

		foreach (self::PHP_FILES as $rel)
			{
			if (is_file($base . '/' . $rel))
				{
				$files[] = $rel;
				}
			else
				{
				$missing[] = $rel;
				}
			}

		$files = array_values(array_unique($files));
		sort($files);

		return ['files' => $files, 'missing' => $missing];
		}

	/**
	 * What a finding says, in a template or in PHP.
	 *
	 * @param array{line:int, kind:string, word:string} $p
	 */
	public static function message(array $p, bool $template): string
		{
		$why = $template ? '{{-- word: why --}}' : '// word: why';

		switch ($p['kind'])
			{
			case self::TEXT:
				return '"' . $p['word'] . '" is one of the site\'s words: print ' . self::call($p['word'])
					. ', or put ' . $why . ' on the line if the ordinary English word is meant';

			case self::ARTICLE:
				return '"a" or "an" directly before a word call: the word can change ("an" + "Unit"); say it another way'
					. ' ("any", "this", "New ...") (P14-Q3 A)';

			case self::PLURAL:
				return 'a word call followed by "s": the plural is stored, never made; use bfm_label(key, true)';

			case self::LOWER:
				return 'a case function around a word call spoils a word such as "UK office"; use bfm_label(key, plural, true)';

			case self::QUOTED:
				return '"' . $p['word'] . '" in quoted text inside {{ }}, a directive or <?php ?> is one of the site\'s words: print '
					. self::call($p['word']) . ', or put ' . $why . ' on the line if the ordinary English word is meant';

			case self::SINGLE:
				return '\'' . $p['word'] . '\' alone in a string (a label, or a count\'s noun) is one of the site\'s words: print '
					. self::call($p['word']) . ', or put ' . $why . ' on the line if it is a key, not text';
			}

		return $p['kind'];
		}

	// ------------------------------------------------------------ internals

	/** The call that prints $word as written: its key, plural, mid-sentence. */
	private static function call(string $word): string
		{
		$lower  = strtolower($word);
		$plural = str_ends_with($lower, 's');
		$key    = $plural ? substr($lower, 0, -1) : $lower;
		$mid    = ctype_lower($word[0]);

		return 'bfm_label(\'' . $key . '\'' . ($plural || $mid ? ', ' . ($plural ? 'true' : 'false') : '') . ($mid ? ', true' : '') . ')';
		}

	/**
	 * A finding from code inside a template: quoted text is measured only;
	 * the calls' own faults are the rule's.
	 *
	 * @param array{line:int, kind:string, word:string} $p
	 * @return array{line:int, kind:string, word:string}
	 */
	private static function fromCode(array $p): array
		{
		if ($p['kind'] === self::TEXT || $p['kind'] === self::SINGLE)
			{
			$p['kind'] = self::QUOTED;
			}

		return $p;
		}

	/** The source with every <?php ?> block blanked (newlines kept). */
	private static function maskPhp(string $source): string
		{
		$out = '';

		foreach (token_get_all($source) as $t)
			{
			$text = is_array($t) ? $t[1] : $t;
			$out .= is_array($t) && $t[0] === T_INLINE_HTML ? $text : self::spaces($text, self::HOLE);
			}

		return $out;
		}

	/**
	 * The end (exclusive) of a directive at $i, or null when the @ starts no
	 * directive (Compiler::tryDirective's rules).
	 */
	private static function directive(string $text, int $i): ?int
		{
		if ($i > 0 && preg_match('/[A-Za-z0-9_.]/', $text[$i - 1]) === 1)
			{
			return null;
			}

		if (preg_match('/\G@([a-z]+)/', $text, $m, 0, $i) !== 1)
			{
			return null;
			}

		$names = Compiler::directiveNames();

		if (!isset($names[$m[1]]))
			{
			return null;
			}

		$pos = $i + strlen($m[0]);

		if (!$names[$m[1]])
			{
			return $pos;
			}

		$p = $pos;

		while ($p < strlen($text) && ($text[$p] === ' ' || $text[$p] === "\t"))
			{
			$p++;
			}

		if (($text[$p] ?? '') !== '(')
			{
			return $pos;   // the compiler refuses it; rules 1 and 2 report it
			}

		$close = self::findClose($text, $p + 1, ')', true);

		return $close === null ? strlen($text) : $close + 1;
		}

	/** One tag, blanked but for the values a person reads. */
	private static function maskTag(array $x): string
		{
		$tag  = $x[0];
		$name = strtolower($x[2]);
		$out  = self::spaces($tag, ' ');

		if ($x[1] === '/')
			{
			return $out;
			}

		$attrs  = $x[3];
		$offset = 1 + strlen($x[2]);
		$type   = preg_match('~(?<![\w-])type\s*=\s*["\']?\s*([A-Za-z]+)~i', $attrs, $tm) === 1 ? strtolower($tm[1]) : '';
		$button = $name === 'button' || ($name === 'input' && in_array($type, ['submit', 'button', 'reset'], true));

		if (preg_match_all('~([^\s"\'>/=]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~', $attrs, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1)
			{
			return $out;
			}

		foreach ($mm as $a)
			{
			$attr = strtolower($a[1][0]);

			if (!in_array($attr, ['title', 'alt', 'placeholder', 'aria-label'], true) && !($attr === 'value' && $button))
				{
				continue;
				}

			foreach ([3, 4, 5] as $g)
				{
				if (isset($a[$g]) && $a[$g][1] >= 0 && $a[$g][0] !== '')
					{
					$out = substr_replace($out, $a[$g][0], $offset + $a[$g][1], strlen($a[$g][0]));
					break;
					}
				}
			}

		return $out;
		}

	private static function isSql(string $body): bool
		{
		return preg_match('~\A[\s(,]*([A-Z_]+)(?![A-Za-z0-9_])~', $body, $m) === 1 && in_array($m[1], self::SQL_FIRST, true);
		}

	/** After the string at $i: "." then, through an optional case function, bfm_label. */
	private static function callAfter(array $tokens, int $i): bool
		{
		$dot = self::next($tokens, $i);

		if ($dot === null || $tokens[$dot] !== '.')
			{
			return false;
			}

		$k = self::next($tokens, $dot);

		if ($k !== null && is_array($tokens[$k]) && in_array(strtolower(ltrim($tokens[$k][1], '\\')), self::CASE_FUNCTIONS, true))
			{
			$open = self::next($tokens, $k);
			$k    = $open !== null && $tokens[$open] === '(' ? self::next($tokens, $open) : null;
			}

		return $k !== null && is_array($tokens[$k]) && strtolower(ltrim($tokens[$k][1], '\\')) === 'bfm_label';
		}

	private static function next(array $tokens, int $i): ?int
		{
		for ($j = $i + 1, $n = count($tokens); $j < $n; $j++)
			{
			if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
				{
				return $j;
				}
			}

		return null;
		}

	private static function prev(array $tokens, int $i): ?int
		{
		for ($j = $i - 1; $j >= 0; $j--)
			{
			if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
				{
				return $j;
				}
			}

		return null;
		}

	/** The ")" that closes the "(" at $open, or null. */
	private static function closeParen(array $tokens, int $open): ?int
		{
		$depth = 0;

		for ($j = $open, $n = count($tokens); $j < $n; $j++)
			{
			$t = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];

			if ($t === '(')
				{
				$depth++;
				}
			elseif ($t === ')' && --$depth === 0)
				{
				return $j;
				}
			}

		return null;
		}

	/**
	 * Position of $close at or after $from, skipping PHP string literals;
	 * with $parens, nested ( ) are balanced (Compiler::findClose's rules).
	 */
	private static function findClose(string $text, int $from, string $close, bool $parens = false): ?int
		{
		$len   = strlen($text);
		$quote = null;
		$depth = 0;

		for ($i = $from; $i < $len; $i++)
			{
			$c = $text[$i];

			if ($quote !== null)
				{
				if ($c === '\\')
					{
					$i++;
					}
				elseif ($c === $quote)
					{
					$quote = null;
					}
				continue;
				}

			if ($c === '"' || $c === "'")
				{
				$quote = $c;
				continue;
				}

			if ($parens)
				{
				if ($c === '(')
					{
					$depth++;
					}
				elseif ($c === ')')
					{
					if ($depth === 0)
						{
						return $i;
						}
					$depth--;
					}
				continue;
				}

			if (substr_compare($text, $close, $i, strlen($close)) === 0)
				{
				return $i;
				}
			}

		return null;
		}

	private static function blank(string $text, int $from, int $to, string $with): string
		{
		return substr_replace($text, self::spaces(substr($text, $from, $to - $from), $with), $from, $to - $from);
		}

	/** $text with every byte but a newline replaced by $with (one byte). */
	private static function spaces(string $text, string $with): string
		{
		return (string) preg_replace('~[^\n]~', $with, $text);
		}

	private static function lineOf(string $text, int $offset): int
		{
		return 1 + substr_count($text, "\n", 0, min($offset, strlen($text)));
		}

	/**
	 * @param list<array{line:int, kind:string, word:string}> $out
	 * @return list<array{line:int, kind:string, word:string}>
	 */
	private static function sorted(array $out): array
		{
		usort($out, static fn (array $a, array $b): int => [$a['line'], $a['kind']] <=> [$b['line'], $b['kind']]);

		return $out;
		}
	}
