<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ExifReader;

/**
 * Redraws an uploaded picture (C4 Q8 C, §4 step 7): reads its pixels and
 * writes a fresh file of the same kind, so the location a phone wrote into
 * it, and anything else hidden in it, is left behind. The camera's "this
 * way up" is applied to the pixels first, since it is dropped with the
 * rest. A thumbnail, at most THUMB pixels on the long side, is made from
 * the redrawn copy.
 *
 * GD only. Animated GIFs come out still (the original is kept for members).
 */
final class PictureRedraw
	{
	public const THUMB    = 400;
	public const MAX_SIDE = 30000;

	public const JPEG_QUALITY  = 90;
	public const THUMB_QUALITY = 85;

	/**
	 * @return array{state:string, width:int, height:int, gps:bool, thumbType:string}
	 *   state 'redrawn'    $out written; $thumb written when thumbType is not ''
	 *         'too-large'  more pixels than this server can redraw: nothing written
	 *         'unreadable' GD could not read it (an animated WebP, say): nothing written
	 */
	public static function run(string $in, string $which, string $out, string $thumb, int $maxPixels): array
		{
		$info   = @getimagesize($in);
		$width  = is_array($info) ? (int) $info[0] : 0;
		$height = is_array($info) ? (int) $info[1] : 0;
		$exif   = ExifReader::read(ByteSource::file($in));
		$result = ['state' => 'unreadable', 'width' => $width, 'height' => $height, 'gps' => $exif['gps'], 'thumbType' => ''];

		if ($width < 1 || $height < 1)
			{
			return $result;
			}

		if ($width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > $maxPixels)
			{
			return ['state' => 'too-large'] + $result;
			}

		$im = self::quietly(static fn () => match ($which)
			{
			'jpeg' => imagecreatefromjpeg($in),
			'png'  => imagecreatefrompng($in),
			'gif'  => imagecreatefromgif($in),
			'webp' => imagecreatefromwebp($in),
			});

		if (!$im instanceof \GdImage)
			{
			return $result;
			}

		$im = self::upright($im, $exif['orientation']);

		$saved = self::quietly(static function () use ($im, $which, $out): bool
			{
			if ($which !== 'jpeg')
				{
				imagesavealpha($im, true);
				}

			return match ($which)
				{
				'jpeg' => imagejpeg($im, $out, self::JPEG_QUALITY),
				'png'  => imagepng($im, $out, 6),
				'gif'  => imagegif($im, $out),
				'webp' => imagewebp($im, $out, self::JPEG_QUALITY),
				};
			});

		if ($saved !== true || !is_file($out) || filesize($out) === 0)
			{
			@unlink($out);
			return $result;
			}

		$w = imagesx($im);
		$h = imagesy($im);

		$result = ['state' => 'redrawn', 'width' => $w, 'height' => $h, 'gps' => $exif['gps'], 'thumbType' => ''];

		if (max($w, $h) > self::THUMB)
			{
			$result['thumbType'] = self::thumbnail($im, $which, $thumb);
			}

		return $result;
		}

	/** Applies the EXIF orientation (1-8) to the pixels. */
	private static function upright(\GdImage $im, int $orientation): \GdImage
		{
		// imagerotate turns anticlockwise; 270 is a quarter turn clockwise.
		$turn = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
		$flip = [2 => IMG_FLIP_HORIZONTAL, 4 => IMG_FLIP_HORIZONTAL, 5 => IMG_FLIP_HORIZONTAL, 7 => IMG_FLIP_HORIZONTAL][$orientation] ?? 0;

		if ($turn !== 0)
			{
			$turned = imagerotate($im, $turn, 0);

			if ($turned instanceof \GdImage)
				{
				$im = $turned;
				}
			}

		if ($flip !== 0)
			{
			imageflip($im, $flip);
			}

		return $im;
		}

	/** @return string the thumbnail's Content-Type, or '' when it could not be made */
	private static function thumbnail(\GdImage $im, string $which, string $path): string
		{
		$w     = imagesx($im);
		$h     = imagesy($im);
		$scale = self::THUMB / max($w, $h);
		$tw    = max(1, (int) round($w * $scale));
		$th    = max(1, (int) round($h * $scale));

		if (!imageistruecolor($im))
			{
			imagepalettetotruecolor($im);
			}

		$t = imagecreatetruecolor($tw, $th);

		if (!$t instanceof \GdImage)
			{
			return '';
			}

		$jpeg = $which === 'jpeg';

		if (!$jpeg)
			{
			imagealphablending($t, false);
			imagesavealpha($t, true);
			imagefill($t, 0, 0, imagecolorallocatealpha($t, 0, 0, 0, 127));
			}

		imagecopyresampled($t, $im, 0, 0, 0, 0, $tw, $th, $w, $h);

		$type = $jpeg ? 'image/jpeg' : ($which === 'webp' ? 'image/webp' : 'image/png');
		$ok   = self::quietly(static fn (): bool => match ($type)
			{
			'image/jpeg' => imagejpeg($t, $path, self::THUMB_QUALITY),
			'image/webp' => imagewebp($t, $path, self::THUMB_QUALITY),
			default      => imagepng($t, $path, 6),
			});

		return $ok === true && is_file($path) ? $type : '';
		}

	/** Runs a GD call with its warnings (damaged data) silenced. */
	private static function quietly(callable $fn): mixed
		{
		set_error_handler(static fn (): bool => true);

		try
			{
			return $fn();
			}
		catch (\ValueError)
			{
			return false;
			}
		finally
			{
			restore_error_handler();
			}
		}
	}
