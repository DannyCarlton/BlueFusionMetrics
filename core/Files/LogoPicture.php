<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * The logo's own copy (M3 Part 6b): made from the picture FileIntake has
 * already redrawn (C4 §4 step 7: read pixel by pixel and written fresh, so
 * nothing hidden in the upload is kept), made smaller when it is larger
 * than a logo needs. The top bar draws it 2rem high and a printed page
 * about 1.5 cm: MAX_WIDTH by MAX_HEIGHT is room enough for a sharp picture
 * on a high-resolution screen and on paper.
 *
 * Same kind out as in (a PNG's or WebP's see-through parts kept). GD only.
 * Pure apart from the two files: tested in template-selftest.
 */
final class LogoPicture
	{
	public const MAX_WIDTH  = 1200;
	public const MAX_HEIGHT = 400;

	/** Smaller than this on either side is not a logo anyone could read. */
	public const MIN_SIDE = 16;

	public const QUALITY = 90;

	/**
	 * Writes $out from $in (a redrawn picture of kind $kind: png, jpeg or
	 * webp): $in itself when it fits, else scaled down to fit, keeping its
	 * proportions.
	 *
	 * @return array{width:int, height:int, scaled:bool}
	 * @throws UploadRefused too small, or not readable as its kind
	 */
	public static function make(string $in, string $kind, string $out): array
		{
		$info = @getimagesize($in);
		$w    = is_array($info) ? (int) $info[0] : 0;
		$h    = is_array($info) ? (int) $info[1] : 0;

		if ($w < 1 || $h < 1)
			{
			throw new UploadRefused('This picture could not be read, so it cannot be the logo.');
			}

		if ($w < self::MIN_SIDE || $h < self::MIN_SIDE)
			{
			throw new UploadRefused('This picture is ' . $w . ' by ' . $h . ' pixels: too small to read as a logo. Use one at least '
				. self::MIN_SIDE . ' pixels on each side (100 or more high looks best).');
			}

		[$tw, $th] = self::fit($w, $h);

		if ($tw === $w && $th === $h)
			{
			if (!@copy($in, $out))
				{
				throw new \RuntimeException('Cannot copy the logo in its work folder.');
				}

			return ['width' => $w, 'height' => $h, 'scaled' => false];
			}

		$im = self::quietly(static fn () => match ($kind)
			{
			'jpeg' => imagecreatefromjpeg($in),
			'png'  => imagecreatefrompng($in),
			'webp' => imagecreatefromwebp($in),
			default => false,
			});

		if (!$im instanceof \GdImage)
			{
			throw new UploadRefused('This picture could not be read, so it cannot be the logo.');
			}

		if (!imageistruecolor($im))
			{
			imagepalettetotruecolor($im);
			}

		$t = imagecreatetruecolor($tw, $th);

		if (!$t instanceof \GdImage)
			{
			throw new \RuntimeException('Cannot make the smaller logo.');
			}

		if ($kind !== 'jpeg')
			{
			imagealphablending($t, false);
			imagesavealpha($t, true);
			imagefill($t, 0, 0, imagecolorallocatealpha($t, 0, 0, 0, 127));
			}

		imagecopyresampled($t, $im, 0, 0, 0, 0, $tw, $th, $w, $h);

		$ok = self::quietly(static fn (): bool => match ($kind)
			{
			'jpeg' => imagejpeg($t, $out, self::QUALITY),
			'webp' => imagewebp($t, $out, self::QUALITY),
			default => imagepng($t, $out, 6),
			});

		if ($ok !== true || !is_file($out) || filesize($out) === 0)
			{
			@unlink($out);
			throw new \RuntimeException('Cannot write the smaller logo.');
			}

		return ['width' => $tw, 'height' => $th, 'scaled' => true];
		}

	/**
	 * The size a $w by $h picture is kept at: itself when it fits inside
	 * MAX_WIDTH by MAX_HEIGHT, else the largest that fits with the same
	 * proportions (never below 1 pixel).
	 *
	 * @return array{0:int, 1:int}
	 */
	public static function fit(int $w, int $h): array
		{
		if ($w <= self::MAX_WIDTH && $h <= self::MAX_HEIGHT)
			{
			return [$w, $h];
			}

		$scale = min(self::MAX_WIDTH / $w, self::MAX_HEIGHT / $h);

		return [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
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
