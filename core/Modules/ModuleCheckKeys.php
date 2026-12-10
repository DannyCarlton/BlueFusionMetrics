<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * The hidden answers of `{behavior check}` (M1 Part 16 step 26a; P15-Q12 A
 * in M1-P15-QUESTIONS-PROPOSED.md).
 *
 * A check page is drawn with, for each question its answer form sits beside,
 * a keyed hash of every right choice; behaviors.js hashes the choice pressed
 * the same way and compares. Nothing in the page names a right choice, and a
 * page copied from one sitting is no use in another.
 *
 *   key    HMAC-SHA-256 of the sitting, keyed by the site's secret key
 *          (config.php app.secret_key, made by the installer; the same key
 *          signs "Stop these emails" links, StopLinks, under its own label).
 *          The sitting is the page's own row ($at.id) on that page of that
 *          module, for that reader, in that account:
 *
 *            bfm-check-v1 \n <account> \n <module> \n <page path> \n
 *            <$at.id> \n <reader>
 *
 *          So no two sittings, pages, modules, readers or accounts share a
 *          key. It is never stored: worked out again on every drawing. It is
 *          written into the page (64 hex digits), since the script needs it.
 *   hash   HMAC-SHA-256 of "<question id>:<choice id>" (decimal, ASCII),
 *          keyed by the key's 32 bytes; 64 lower-case hex digits.
 *
 * What this does not hide (P15-Q12 A's con, accepted): a learner who reads
 * the script and the page can hash every choice and find the right one. It
 * keeps answers out of view-source, as L10a asked, and nothing more. The
 * server never trusts the script: every answer is posted and judged there
 * (all_steps_seen).
 */
final class ModuleCheckKeys
	{
	/** The label inside every key, so this key can never equal another use of the secret. */
	private const LABEL = 'bfm-check-v1';

	public function __construct(private readonly string $secret)
		{
		if (preg_match('/\A[0-9a-f]{64}\z/', $secret) !== 1)
			{
			throw new \LogicException(
				"config.php: 'app' => 'secret_key' must be 64 hexadecimal characters (made by the installer)."
			);
			}
		}

	/**
	 * The sitting's key, as 64 lower-case hex digits.
	 *
	 * @throws \LogicException for a module id, page path or number of the wrong shape
	 */
	public function key(int $accountId, string $module, string $path, int $at, int $reader): string
		{
		if ($accountId < 1 || $at < 1 || $reader < 1 || preg_match('/\A[a-z][a-z0-9]{1,11}\z/', $module) !== 1
			|| preg_match('/[\x00-\x20\x7f]/', $path) === 1)
			{
			throw new \LogicException('A check key needs an account, a module id, a page path, the page\'s row and the reader.');
			}

		$msg = implode("\n", [self::LABEL, (string) $accountId, $module, $path, (string) $at, (string) $reader]);

		return hash_hmac('sha256', $msg, (string) hex2bin($this->secret));
		}

	/**
	 * The hash of one choice of one question, under a key from key().
	 *
	 * @throws \LogicException for a key that is not 64 hex digits, or an id below 1
	 */
	public static function hash(string $key, int $question, int $choice): string
		{
		if (preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1 || $question < 1 || $choice < 1)
			{
			throw new \LogicException('A check hash needs a key of 64 hex digits and two row ids.');
			}

		return hash_hmac('sha256', $question . ':' . $choice, (string) hex2bin($key));
		}

	/**
	 * The hashes a page draws: question id => the hashes of its right choices,
	 * in id order (a question with none gets an empty list: every choice the
	 * learner presses is wrong, and the server says so too).
	 *
	 * @param list<int>                 $questions the rows the check's forms sit beside
	 * @param array<int,list<int>>      $right     question id => its right choices' ids, as the reader may see them
	 * @return array<string,list<string>> keyed by the question id as text, so the JSON is an object
	 */
	public static function hashes(string $key, array $questions, array $right): array
		{
		$out = [];

		foreach ($questions as $q)
			{
			$q    = (int) $q;
			$list = array_values(array_unique(array_map('intval', $right[$q] ?? [])));
			sort($list);
			$out[(string) $q] = array_map(static fn (int $c): string => self::hash($key, $q, $c), $list);
			}

		return $out;
		}
	}
