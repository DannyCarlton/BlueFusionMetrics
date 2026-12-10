<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * A module page's behaviors as the site draws them for its script (M1 Part 15
 * step 25e; P15-Q4, Q7 to Q10 A and the "regardless" list in
 * M1-P15-QUESTIONS-PROPOSED.md, items 1 to 4).
 *
 * The engine reads `{behavior}` blocks and does nothing with them
 * (SheetWalker::behaviors()); ModuleCheck step 9e has held every one to the
 * page it is on at upload. This turns a page's into what
 * public/themes/default/js/behaviors.js reads, and draws the page so that it
 * works with no script at all:
 *
 *   config()  the verbs this site performs, each with only the fields the
 *             script needs: class names held to the engine's rule, action
 *             names, requeue's field as the input name the form sends
 *             (f_<column>), and step's fixed `next` class. Null for a page
 *             with none, so module-page.tpl neither wraps the content nor
 *             loads the script.
 *   json()    that, for a <script type="application/json"> data block,
 *             which is not run, so the Content-Security-Policy (scripts from
 *             the site's own files only) is unchanged. <, >, & and both
 *             quotes are written as \u escapes, so no value can close the
 *             block.
 *   hide()    the no-script page (regardless item 3): reveal's controls and,
 *             on a page with `step`, its `next` controls do nothing without
 *             the script, so they are drawn with the hidden attribute; the
 *             script shows them as real buttons. Every answer, every item
 *             and the `done` content are drawn shown, as the sheet wrote
 *             them. Only start tags the sheet drew are touched: nothing
 *             inside a <form> (a sheet cannot write one, so every form is the
 *             site's own), and only a class written as a whole name.
 *
 * `post` (step 25f): the script sends the action's forms in the background
 * and module pages answer it JSON (core/pages/module-pages.php).
 *
 * `check` (Part 16 step 26a, P15-Q12 A): config() takes, from the drawing,
 * the sitting's key and, for each question a form of the check's action sits
 * beside, the hashes of its right choices (ModuleCheckKeys). They go into the
 * block as
 *
 *   "check": {"items": "card", "action": "answer", "input": "f_choice",
 *             "key": "<64 hex>", "right": {"<question id>": ["<64 hex>", ...]}}
 *
 * with `input` the one field the action's form sends (its `one_of` column).
 * A page whose drawing gave no key (a page with no row of its own, a site
 * without a secret key) gets no `check`: the answers are then judged by the
 * server alone, as with no script.
 */
final class ModuleBehaviors
	{
	/** The configuration's shape; behaviors.js reads only this version. */
	public const VERSION = 1;

	/** A class name, as the engine reads a `class` field (cbs-engine-words.md section 7.8). */
	private const CLASS_NAME = '/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/';

	/** An action or a column name. */
	private const NAME = '/\A[a-z][a-z0-9_]*\z/';

	/**
	 * The behaviors of a page file, from its text: SheetWalker::behaviors() of
	 * the parsed sheet, or [] when the text has no `{behavior}` (the parse is
	 * skipped). Throws whatever the parser throws: the caller has just drawn
	 * the same file, so a throw here is a fault to say, not a sheet to refuse.
	 *
	 * @return list<array{verb:string,fields:array<string,mixed>,line:int}>
	 */
	public static function ofSheet(string $text, string $where): array
		{
		if (preg_match('/\{\s*behavior\b/', $text) !== 1)
			{
			return [];
			}

		return array_values(\CodeBaseEngine\SheetWalker::behaviors(\CodeBaseEngine\SheetParser::parse($text, $where)));
		}

	/**
	 * What behaviors.js reads (see the header), or null when the page has none
	 * this site performs. A field of the wrong shape leaves that behavior out:
	 * the upload check refused such a page, so this is only a guard.
	 *
	 * @param list<array{verb:string,fields:array<string,mixed>,line:int}> $behaviors
	 * @param array{key?:string,input?:string,right?:array<string,list<string>>} $check from the drawing (see the header); [] for none
	 * @return array<string,mixed>|null
	 */
	public static function config(array $behaviors, array $check = []): ?array
		{
		$out = [];

		foreach ($behaviors as $b)
			{
			$f = is_array($b['fields'] ?? null) ? $b['fields'] : [];

			switch ($b['verb'] ?? null)
				{
				case 'reveal':
					if (self::isClass($f['content'] ?? null) && self::isClass($f['control'] ?? null) && self::isClass($f['within'] ?? null))
						{
						$out['reveal'][] = ['content' => $f['content'], 'control' => $f['control'], 'within' => $f['within']];
						}
					break;

				case 'step':
					// One step a page (ModuleCheck step 9e); the first is the one.
					if (!isset($out['step']) && self::isClass($f['items'] ?? null))
						{
						$out['step'] = [
							'items'    => $f['items'],
							'progress' => self::isClass($f['progress'] ?? null) ? $f['progress'] : null,
							'done'     => self::isClass($f['done'] ?? null) ? $f['done'] : null,
							'next'     => SheetHostBfm::STEP_NEXT,
							];
						}
					break;

				case 'requeue':
					$values = self::strings($f['values'] ?? null);

					if (self::isClass($f['items'] ?? null) && self::isName($f['action'] ?? null) && self::isName($f['field'] ?? null) && $values !== [])
						{
						$out['requeue'][] = [
							'items'  => $f['items'],
							'action' => $f['action'],
							'input'  => ModuleForms::FIELD_PREFIX . $f['field'],
							'values' => $values,
							];
						}
					break;

				case 'post':
					if (self::isName($f['action'] ?? null))
						{
						$out['post'][] = ['action' => $f['action']];
						}
					break;

				case 'check':
					// One check a page (ModuleCheck step 9e); the first is the one.
					$right = self::hashMap($check['right'] ?? null);

					if (!isset($out['check']) && self::isClass($f['items'] ?? null) && self::isName($f['action'] ?? null)
						&& is_string($check['key'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $check['key']) === 1
						&& is_string($check['input'] ?? null) && preg_match('/\A' . ModuleForms::FIELD_PREFIX . '[a-z][a-z0-9_]*\z/', $check['input']) === 1
						&& $right !== null)
						{
						$out['check'] = [
							'items'  => $f['items'],
							'action' => $f['action'],
							'input'  => $check['input'],
							'key'    => $check['key'],
							// An object even when empty, so the script reads one shape.
							'right'  => $right === [] ? new \stdClass() : $right,
							];
						}
					break;
				}
			}

		return $out === [] ? null : ['version' => self::VERSION] + $out;
		}

	/**
	 * The configuration as the data block's text. Throws \JsonException for a
	 * value that is not UTF-8 (the parser accepts none).
	 *
	 * @param array<string,mixed> $config
	 */
	public static function json(array $config): string
		{
		return json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
			| JSON_THROW_ON_ERROR);
		}

	/**
	 * The classes drawn hidden for a page with no script (see the header).
	 *
	 * @param array<string,mixed> $config
	 * @return list<string>
	 */
	public static function hiddenWithoutScript(array $config): array
		{
		$out = [];

		foreach ((array) ($config['reveal'] ?? []) as $r)
			{
			$out[] = (string) $r['control'];
			}

		if (isset($config['step']))
			{
			$out[] = (string) $config['step']['next'];
			}

		return array_values(array_unique($out));
		}

	/**
	 * $html with the hidden attribute on every start tag outside a <form> whose
	 * class attribute names one of $classes as a whole name. The engine's
	 * output escapes every value it prints, so no < or > is ever inside a tag
	 * or a run of text, and a tag is found whole. A tag already hidden is left.
	 * Unchanged when the markup cannot be split (a regular-expression limit):
	 * then the controls show and do nothing, which is the lesser fault.
	 *
	 * @param list<string> $classes
	 */
	public static function hide(string $html, array $classes): string
		{
		$want = [];

		foreach ($classes as $c)
			{
			if (self::isClass($c))
				{
				$want[$c] = true;
				}
			}

		if ($want === [])
			{
			return $html;
			}

		$parts = preg_split('~(<form\b.*?</form\s*>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

		if ($parts === false)
			{
			return $html;
			}

		foreach ($parts as $n => $part)
			{
			// Odd parts are the site's own forms (the captured delimiters).
			if ($n % 2 === 1)
				{
				continue;
				}

			$done = preg_replace_callback('~<([A-Za-z][A-Za-z0-9]*)(\s[^<>]*)?>~', static function (array $m) use ($want): string
				{
				$attrs = $m[2] ?? '';

				if ($attrs === '' || preg_match('~\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $attrs, $c) !== 1)
					{
					return $m[0];
					}

				$value = ($c[1] ?? '') !== '' ? $c[1] : ($c[2] ?? '');
				$hit   = false;

				foreach (preg_split('~\s+~', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token)
					{
					if (isset($want[$token]))
						{
						$hit = true;
						break;
						}
					}

				if (!$hit || preg_match('~\shidden(?=[\s=/]|\z)~i', $attrs) === 1)
					{
					return $m[0];
					}

				return str_ends_with($attrs, '/')
					? '<' . $m[1] . rtrim(substr($attrs, 0, -1)) . ' hidden/>'
					: '<' . $m[1] . $attrs . ' hidden>';
				}, $part);

			if ($done === null)
				{
				return $html;
				}

			$parts[$n] = $done;
			}

		return implode('', $parts);
		}

	// ----------------------------------------------------------- internals

	private static function isClass(mixed $v): bool
		{
		return is_string($v) && preg_match(self::CLASS_NAME, $v) === 1;
		}

	private static function isName(mixed $v): bool
		{
		return is_string($v) && preg_match(self::NAME, $v) === 1;
		}

	/**
	 * check's hashes, held to their shape: question id (digits, as text) =>
	 * hashes of 64 lower-case hex digits. Null for anything else.
	 *
	 * @return array<string,list<string>>|null
	 */
	private static function hashMap(mixed $v): ?array
		{
		if (!is_array($v))
			{
			return null;
			}

		$out = [];

		foreach ($v as $q => $list)
			{
			if (preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $q) !== 1 || !is_array($list))
				{
				return null;
				}

			foreach ($list as $h)
				{
				if (!is_string($h) || preg_match('/\A[0-9a-f]{64}\z/', $h) !== 1)
					{
					return null;
					}
				}

			$out[(string) $q] = array_values($list);
			}

		return $out;
		}

	/**
	 * A `strings` field's values, as a list of strings; [] for anything else.
	 *
	 * @return list<string>
	 */
	private static function strings(mixed $v): array
		{
		if (is_string($v))
			{
			return [$v];
			}

		if (!is_array($v))
			{
			return [];
			}

		$out = [];

		foreach ($v as $s)
			{
			if (!is_string($s))
				{
				return [];
				}

			$out[] = $s;
			}

		return $out;
		}
	}
