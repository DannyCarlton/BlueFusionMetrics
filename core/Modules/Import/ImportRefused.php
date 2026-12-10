<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * A whole file the importer will not read (M2 Part 6 step 6b): too large, not
 * UTF-8 or UTF-16 with a mark, an XML file with a DOCTYPE, a CSV of neither
 * shape. getMessage() is written for the person importing, in plain words, and
 * says how to fix it; it never holds a path or anything from the server.
 * A single question that cannot come in is not this: it is a line of
 * ReadQuestions::$refused, and the rest of the file is still read.
 *
 * Step 6c: also an import the confirm will not save (ModulePages::importSave):
 * a question or choice the module's add actions refuse, or new positions past
 * the limit. Nothing was written, and the message says which and why.
 */
final class ImportRefused extends \RuntimeException
	{
	}
