<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * One content file of a bundle that could not be made (M2 Part 9 step 9b,
 * P9-Q2 A): nothing of its project was saved. The message is plain words for
 * the Owner: the file, the row and its short name, and why.
 */
final class BundleContentRefused extends \RuntimeException
	{
	}
