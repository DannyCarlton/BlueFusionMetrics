<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Template\TemplateName;
use Bfm\Core\Template\ThemeAssets;
use Bfm\Core\Template\ThemeManifest;

/**
 * Which theme this account's pages use (M3 Part 6a, Q7 A): the theme an
 * Owner chose on Access > Look, kept as the account setting 'look.theme'
 * (SettingsStore, no migration). An account that has not chosen uses
 * config.php's 'theme', so config.php's value is the choice a new account
 * starts with.
 *
 * Never breaks a page. A stored or configured name that is not a theme
 * name, a theme folder taken away or a theme.json edited into a fault after
 * it was chosen: the default theme is used and one warning is logged a
 * request, naming the theme and why. Before the account is known (an error
 * page at boot) and if the setting cannot be read, config.php's theme.
 *
 * Machinery: holds the settings store; never on Deps. ThemeResolver and
 * ThemeAssets ask it once a request, on first use (core/services.php).
 */
final class ThemeChoice
	{
	/** The account setting that holds the chosen theme's folder name. */
	public const KEY = 'look.theme';

	private ?string $active = null;

	public function __construct(
		private readonly SettingsStore $store,
		private readonly TenantContext $tenant,
		private readonly string $basePath,
		private readonly string $configTheme,
		private readonly string $coreVersion,
		private readonly ?Logger $logger = null,
	)
		{
		}

	/**
	 * config.php's theme: the one an account uses until an Owner chooses.
	 * A name that is not a theme name reads as the default theme.
	 */
	public function configured(): string
		{
		return TemplateName::isThemeName($this->configTheme) ? $this->configTheme : ThemeAssets::DEFAULT_THEME;
		}

	/**
	 * What this account has stored, or null when it has not chosen (or the
	 * value is not a theme name, or cannot be read).
	 */
	public function stored(): ?string
		{
		if (!$this->tenant->isBound())
			{
			return null;
			}

		try
			{
			$raw = $this->store->get(self::KEY);
			}
		catch (\Throwable $e)
			{
			$this->warn('The chosen theme could not be read, so config.php\'s theme is used: ' . $e->getMessage());

			return null;
			}

		return $raw !== null && TemplateName::isThemeName($raw) ? $raw : null;
		}

	/**
	 * The theme this request's pages use: the account's choice, else
	 * config.php's, and the default theme if that one is not sound.
	 */
	public function active(): string
		{
		if ($this->active !== null)
			{
			return $this->active;
			}

		if (!$this->tenant->isBound())
			{
			// Not kept: the account may be bound later in this request.
			return $this->sound($this->configured(), 'in config.php');
			}

		$stored = $this->stored();

		return $this->active = $stored !== null
			? $this->sound($stored, 'chosen for this site on Access > Look')
			: $this->sound($this->configured(), 'in config.php');
		}

	/** Drops the remembered answer (after a choice in the same request). */
	public function forget(): void
		{
		$this->active = null;
		}

	/** $name if its theme.json reads without a fault, else the default theme (with a warning). */
	private function sound(string $name, string $where): string
		{
		if ($name === ThemeAssets::DEFAULT_THEME)
			{
			return $name;
			}

		$loaded = ThemeManifest::load($this->basePath, $name, $this->coreVersion);

		if ($loaded['manifest'] !== null)
			{
			return $name;
			}

		$this->warn('The theme "' . $name . '" ' . $where . ' is faulty, so pages use the default theme: ' . implode(' ', $loaded['faults']));

		return ThemeAssets::DEFAULT_THEME;
		}

	private function warn(string $message): void
		{
		if ($this->logger !== null)
			{
			try
				{
				$this->logger->log('warning', $message);
				}
			catch (\Throwable)
				{
				// A warning must never break a page.
				}
			}
		}
	}
