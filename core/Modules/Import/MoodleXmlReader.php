<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * Moodle XML (M2 Part 6 step 6b; P6-Q3 A, Q4 A and the "Done either way").
 *
 *   <quiz>
 *     <question type="category"><category><text>$course$/top/Unit 1</text></category></question>
 *     <question type="multichoice">
 *       <questiontext format="html"><text><![CDATA[<p>...</p>]]></text></questiontext>
 *       <generalfeedback>...</generalfeedback>
 *       <answer fraction="100" format="html"><text>...</text><feedback>...</feedback></answer>
 *       ...
 *     </question>
 *   </quiz>
 *
 * Read safely: a file with a DOCTYPE is refused before parsing (Moodle never
 * writes one, and only a DOCTYPE can declare entities); it is parsed with the
 * network off (LIBXML_NONET) and without substituting or loading anything
 * (no LIBXML_NOENT, LIBXML_DTDLOAD or LIBXML_PARSEHUGE), so only XML's own
 * five entities and numbered characters are read. The encoding the file
 * declares is dropped: QuestionText::decode() has already made it UTF-8.
 *
 * Only `multichoice` comes in; every other type is refused by its line and
 * kind, `description` skipped and counted, `category` names the questions
 * after it. An answer's fraction 100 is right, 0 or below wrong, anything
 * between a part mark (refused). Text in html or moodle_auto_format is made
 * plain; plain_text and markdown kept as written, spaces made one. A picture
 * (a <file> or an <img> in the question or a choice) refuses the question.
 * Per-choice and general feedback is dropped and counted (Moodle's stock
 * "Your answer is correct." lines are not counted).
 */
final class MoodleXmlReader
	{
	private const KINDS = [
		'truefalse'          => 'a true/false question',
		'shortanswer'        => 'a short-answer question',
		'matching'           => 'a matching question',
		'randomsamatch'      => 'a matching question',
		'numerical'          => 'a number question',
		'essay'              => 'an essay question',
		'multianswer'        => 'a fill-in (embedded answers) question',
		'calculated'         => 'a calculated question',
		'calculatedsimple'   => 'a calculated question',
		'calculatedmulti'    => 'a calculated question',
		'ddwtos'             => 'a drag-and-drop question',
		'ddimageortext'      => 'a drag-and-drop question',
		'ddmarker'           => 'a drag-and-drop question',
		'gapselect'          => 'a select-missing-words question',
		'ordering'           => 'an ordering question',
		];

	/** @return array{format:string, title:string, items:list<array<string,mixed>>} */
	public static function read(string $text): array
		{
		if (preg_match('/<!DOCTYPE/i', $text) === 1 || preg_match('/<!ENTITY/i', $text) === 1)
			{
			throw new ImportRefused('The XML file declares a DOCTYPE, which Moodle never writes, so it is not read. Export the questions from'
				. ' Moodle again, as "Moodle XML format".');
			}

		$xml  = (string) preg_replace('/\A(\s*<\?xml\b[^>]*?)\s+encoding\s*=\s*(["\'])[^"\']*\2/i', '$1', $text);
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors(true);
		libxml_clear_errors();

		try
			{
			$ok  = $doc->loadXML($xml, LIBXML_NONET);
			$err = libxml_get_errors();
			}
		finally
			{
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
			}

		$err = array_values(array_filter($err, static fn (\LibXMLError $e): bool => $e->level >= LIBXML_ERR_ERROR));

		if (!$ok || $err !== [] || $doc->documentElement === null)
			{
			$e = $err[0] ?? null;

			throw new ImportRefused('The XML could not be read' . ($e !== null ? ': line ' . $e->line . ', ' . rtrim(trim($e->message), '.') : '')
				. '. Check that it is the whole file Moodle exported.');
			}

		$root = $doc->documentElement;

		if ($root->nodeName !== 'quiz')
			{
			throw new ImportRefused('The XML is not a Moodle question file: it starts with <' . substr($root->nodeName, 0, 40) . '>, not <quiz>.');
			}

		$items    = [];
		$category = '';

		foreach ($root->childNodes as $q)
			{
			if (!$q instanceof \DOMElement || $q->nodeName !== 'question')
				{
				continue;
				}

			$line = $q->getLineNo();
			$type = $q->getAttribute('type');
			$base = ['line' => $line, 'where' => 'line ' . $line, 'category' => $category];

			if ($type === 'category')
				{
				$category = QuestionText::category(self::text(self::child($q, 'category')));
				continue;
				}

			$qt     = self::child($q, 'questiontext');
			$format = $qt !== null && $qt->getAttribute('format') !== '' ? $qt->getAttribute('format') : 'html';
			$raw    = self::text($qt);
			$qtext  = self::clean($raw, $format);
			$base  += ['text' => $qtext];

			if ($type === 'description')
				{
				$items[] = $base + ['skipped' => 'a description (text with no answers)'];
				continue;
				}

			if ($type !== 'multichoice')
				{
				$items[] = $base + ['reason' => 'it is ' . (self::KINDS[$type] ?? 'a question of the kind "' . substr($type, 0, 40) . '"')];
				continue;
				}

			if (($qt !== null && self::child($qt, 'file') !== null) || ($format !== 'plain_text' && QuestionText::picture($raw)))
				{
				$items[] = $base + ['reason' => 'it has a picture'];
				continue;
				}

			$feedback = QuestionText::plain(self::text(self::child($q, 'generalfeedback'))) !== '';
			$choices  = [];
			$refusal  = null;
			$k        = 0;

			foreach ($q->childNodes as $a)
				{
				if (!$a instanceof \DOMElement || $a->nodeName !== 'answer')
					{
					continue;
					}

				$k++;
				$af   = $a->getAttribute('format') !== '' ? $a->getAttribute('format') : $format;
				$araw = self::text($a);

				if (self::child($a, 'file') !== null || ($af !== 'plain_text' && QuestionText::picture($araw)))
					{
					$refusal = 'choice ' . $k . ' has a picture';
					break;
					}

				$fraction = trim($a->getAttribute('fraction'));
				$w        = is_numeric($fraction) ? (float) $fraction : 0.0;

				if ($w > 0 && $w !== 100.0)
					{
					$refusal = 'choice ' . $k . ' is worth ' . rtrim(rtrim(number_format($w, 5, '.', ''), '0'), '.') . '% (part marks)';
					break;
					}

				$feedback  = $feedback || QuestionText::plain(self::text(self::child($a, 'feedback'))) !== '';
				$choices[] = ['text' => self::clean($araw, $af), 'right' => $w === 100.0];
				}

			$items[] = $refusal !== null ? $base + ['reason' => $refusal] : $base + ['choices' => $choices, 'drawn' => false, 'feedback' => $feedback];
			}

		return ['format' => 'xml', 'title' => '', 'items' => $items];
		}

	private static function child(?\DOMElement $el, string $name): ?\DOMElement
		{
		if ($el === null)
			{
			return null;
			}

		foreach ($el->childNodes as $c)
			{
			if ($c instanceof \DOMElement && $c->nodeName === $name)
				{
				return $c;
				}
			}

		return null;
		}

	/** An element's <text> child, as written (CDATA read as text). */
	private static function text(?\DOMElement $el): string
		{
		return self::child($el, 'text')?->textContent ?? '';
		}

	private static function clean(string $s, string $format): string
		{
		return $format === 'plain_text' || $format === 'markdown' ? QuestionText::squash($s) : QuestionText::plain($s);
		}
	}
