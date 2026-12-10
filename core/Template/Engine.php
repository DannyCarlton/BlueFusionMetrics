<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

require_once __DIR__ . '/helpers.php';

/**
 * Renders templates (A2): find with the resolver, compile once, run.
 *
 *   $html = $engine->render('home', ['account' => 7]);
 *
 * What it guarantees:
 *
 *   - A compiled template runs inside a static closure with only the data it
 *     was given as variables, plus $__env (this engine, for the directives).
 *     No $this, no container, no Deps, no database handle.
 *   - Data keys must be plain PHP variable names; names starting "__" belong
 *     to the engine and are refused.
 *   - Compiled files live in the cache folder, one per source file. A file's
 *     name includes the source's modification time and size and the compiler
 *     version, so any change produces a fresh compile. Written to a temporary
 *     file first and renamed into place: a half-written file is never run.
 *   - A failure inside a template is rethrown as TemplateError naming the .tpl
 *     file and line, never the cache file.
 *   - Output buffers opened here are always closed here, even on failure, so
 *     the error handler never inherits a half-rendered page.
 *
 * Layout inheritance (Q10): a template that calls @extends renders first; its
 * sections are collected; then the parent renders and @yield places them. The
 * child's text outside sections is discarded, as in Blade.
 */
final class Engine
	{
	private const MAX_DEPTH = 20;

	/** @var array<string,string> finished sections, name => HTML */
	private array $sections = [];

	/** @var list<string> sections being captured */
	private array $sectionStack = [];

	/** @var list<?string> one slot per template being rendered: the layout it extends */
	private array $extendStack = [];

	/** @var list<string> names being rendered, for the depth error */
	private array $chain = [];

	private string $placeholder;

	/**
	 * Values every template can read as variables (B1: $currentUser),
	 * worked out fresh at the start of each top-level render.
	 *
	 * @var array<string, \Closure(): mixed>
	 */
	private array $shared = [];

	/** @var (\Closure(): string)|null makes (if needed) and returns the form secret */
	private ?\Closure $formSecretIssue = null;

	/** @var (\Closure(): ?string)|null the form secret if one exists, without making one */
	private ?\Closure $formSecretPeek = null;

	/** @var (\Closure(string, array<string,mixed>): string)|null what @plugins draws (M1 Part 4) */
	private ?\Closure $pluginSource = null;

	/** The icon sprite's address (M3 Part 5d); null until core/services.php sets it. */
	private ?string $iconSprite = null;

	public function __construct(
		private readonly ThemeResolver $resolver,
		private readonly Compiler $compiler,
		private readonly string $cacheDir,
	)
		{
		$this->placeholder = '<!--bfm-parent-' . bin2hex(random_bytes(8)) . '-->';
		}

	public function resolver(): ThemeResolver
		{
		return $this->resolver;
		}

	/**
	 * Makes a value available to every template as $name. The closure runs at
	 * the start of each top-level render, so it sees the current request
	 * state (e.g. whether the session middleware has run yet). A page that
	 * passes data under the same name is refused, so a shared value cannot
	 * be silently replaced.
	 */
	public function share(string $name, \Closure $value): void
		{
		$this->checkData([$name => null]);
		$this->shared[$name] = $value;
		}

	/**
	 * Where @csrf and @csrfmeta get the form secret (B1 step 5). Wired in
	 * core/services.php to SessionContext; templates never touch the session.
	 *
	 *   $issue  returns the secret, making a guest one if none exists yet
	 *           (SessionContext::formSecret()); used by @csrf, because a form
	 *           that is shown must be submittable
	 *   $peek   returns the secret only if one already exists; used by
	 *           @csrfmeta, so a page with no form gives a visitor no cookie
	 *
	 * @param \Closure(): string  $issue
	 * @param \Closure(): ?string $peek
	 */
	public function setFormSecretSource(\Closure $issue, \Closure $peek): void
		{
		$this->formSecretIssue = $issue;
		$this->formSecretPeek  = $peek;
		}

	/**
	 * Where @plugins gets what modules add to a named point (M1 Part 4,
	 * P4 correction 1). Wired in core/services.php to ModulePoints::fire(),
	 * as the form secret is to SessionContext: the engine itself holds no
	 * Deps and no database. The closure returns HTML the CodeBase Engine has
	 * already escaped or sanitized for the point, so it is printed as it is.
	 *
	 * @param \Closure(string, array<string,mixed>): string $fire
	 */
	public function setPluginSource(\Closure $fire): void
		{
		$this->pluginSource = $fire;
		}

	/**
	 * Where @icon's sprite is (M3 Part 5d): its address under the install's
	 * folder, set by core/services.php from ThemeAssets::coreAssets() and
	 * Icons::SPRITE, as the form secret's source is.
	 */
	public function setIconSprite(string $url): void
		{
		$this->iconSprite = $url;
		}

	/**
	 * Render a template to a string.
	 *
	 * @param array<string,mixed> $data
	 */
	public function render(string $name, array $data = []): string
		{
		// A top-level render starts clean. (Nested renders -- @include, the
		// parent layout -- come through renderTemplate() and share state.)
		$outer = $this->chain === [];

		if ($outer)
			{
			$this->sections     = [];
			$this->sectionStack = [];
			$this->extendStack  = [];
			}

		try
			{
			$html = $this->renderTemplate($name, $outer ? $this->withShared($this->checkData($data)) : $this->checkData($data));
			}
		finally
			{
			if ($outer)
				{
				$this->chain = [];
				}
			}

		// Any @parent left unfilled (no parent section existed) becomes empty.
		return $outer ? str_replace($this->placeholder, '', $html) : $html;
		}

	/**
	 * @param array<string,mixed> $data already checked
	 */
	private function renderTemplate(string $name, array $data): string
		{
		if (count($this->chain) >= self::MAX_DEPTH)
			{
			throw new TemplateError(
				'Templates nested more than ' . self::MAX_DEPTH . ' deep: ' . implode(' > ', $this->chain) . ' > ' . $name
			);
			}

		$this->chain[]       = $name;
		$this->extendStack[] = null;
		$openBefore          = count($this->sectionStack);

		try
			{
			$source   = $this->resolver->resolve($name);
			$compiled = $this->compiled($source);
			$html     = $this->evaluate($compiled, $source, $data);
			$parent   = array_pop($this->extendStack);

			// A section this template opened must also be closed by it. (An
			// @include inside a section runs while that section is open;
			// comparing with the depth on entry keeps that legitimate case.)
			if (count($this->sectionStack) > $openBefore)
				{
				$open = end($this->sectionStack);
				array_splice($this->sectionStack, $openBefore);
				throw new TemplateError('@section(\'' . $open . '\') in "' . $name . '" is never ended.', $source);
				}

			if ($parent !== null)
				{
				$html = $this->renderTemplate($parent, $data);
				}
			}
		finally
			{
			array_pop($this->chain);
			}

		return $html;
		}

	// ------------------------------------------------------------- directives
	// Called from compiled templates through $__env. Public for that reason only.

	public function extend(string $layout): void
		{
		$last = count($this->extendStack) - 1;

		if ($last < 0)
			{
			throw new TemplateError('@extends used outside a template render.');
			}

		$this->extendStack[$last] = $layout;
		}

	public function startSection(string $name): void
		{
		$this->sectionStack[] = $name;
		ob_start();
		}

	/**
	 * Ends the current section. With $show (the @show directive) the section
	 * is also printed where it stands, which is how a layout gives a section
	 * default content that a page may replace or extend with @parent.
	 */
	public function stopSection(bool $show = false): string
		{
		if ($this->sectionStack === [])
			{
			throw new TemplateError('@endsection without a matching @section.');
			}

		$name    = array_pop($this->sectionStack);
		$content = (string) ob_get_clean();

		// Children render before their layouts, so an existing entry is the
		// child's version and wins. Its @parent marker takes this content.
		if (isset($this->sections[$name]))
			{
			$this->sections[$name] = str_replace($this->placeholder, $content, $this->sections[$name]);
			}
		else
			{
			$this->sections[$name] = $content;
			}

		return $show ? $this->sections[$name] : '';
		}

	/**
	 * @section('title', $value): a short section, escaped.
	 */
	public function sectionValue(string $name, mixed $value): void
		{
		if (!isset($this->sections[$name]))
			{
			$this->sections[$name] = bfm_e($value);
			}
		}

	/**
	 * @yield('name', 'default'): the section's HTML, or the escaped default.
	 */
	public function yieldSection(string $name, mixed $default = ''): string
		{
		return $this->sections[$name] ?? bfm_e($default);
		}

	public function parentPlaceholder(): string
		{
		return $this->placeholder;
		}

	/**
	 * A section's HTML from the most recent top-level render, or null if that
	 * render did not set it. B2: a mail template names its subject with
	 * @section('subject', ...), and Mailer reads it back here. Valid until
	 * the next top-level render starts.
	 */
	public function section(string $name): ?string
		{
		return $this->chain === [] ? ($this->sections[$name] ?? null) : null;
		}

	/**
	 * @include('name', [extra]): renders a partial with the including
	 * template's variables plus the extras.
	 *
	 * @param array<string,mixed> $vars  get_defined_vars() of the caller
	 * @param array<string,mixed> $extra
	 */
	public function includeTemplate(array $vars, string $name, array $extra = []): string
		{
		$data = [];

		foreach ($vars as $key => $value)
			{
			if (is_string($key) && !str_starts_with($key, '__'))
				{
				$data[$key] = $value;
				}
			}

		// An include has no layout of its own to hand back; it runs as a plain
		// nested render sharing this engine's section state.
		return $this->renderTemplate($name, $this->checkData($extra) + $data);
		}

	/**
	 * @plugins('point', [records]): what modules add to a named point, drawn
	 * by the CodeBase Engine (M1 Part 4). The template hands over only the
	 * point's records beyond $reader and $account, which the site fills
	 * (core/Modules/ModulePoints.php says what each point takes). A point
	 * name that is not registered throws, so the error names the template
	 * being rendered and the point.
	 *
	 * With no source set (an engine built by hand, as template-selftest's
	 * are) it draws nothing.
	 *
	 * @param array<string,mixed> $records
	 */
	public function plugins(string $point, array $records = []): string
		{
		if ($this->pluginSource === null)
			{
			return '';
			}

		return ($this->pluginSource)($point, $records);
		}

	/**
	 * @csrf: the hidden form field carrying the form secret. Every POST form
	 * needs one or CsrfMiddleware refuses it; bin/template-check.php reports
	 * any POST form without it (FormCheck, B1 step 7).
	 */
	public function csrfField(): string
		{
		if ($this->formSecretIssue === null)
			{
			// A form without its secret would only fail on submit with a 403.
			// Fail here instead, where the cause is obvious.
			throw new TemplateError('@csrf used, but no form secret source is set on the engine.');
			}

		return '<input type="hidden" name="_csrf" value="' . bfm_e(($this->formSecretIssue)()) . '">';
		}

	/**
	 * @csrfmeta: <meta name="csrf-token"> for script requests (passkeys),
	 * which send it back as X-CSRF-Token. Prints nothing when no secret
	 * exists yet, so it never makes a visitor's cookie on its own. A layout
	 * renders after its page, so a page with a @csrf form has already made
	 * the secret by the time the layout's <head> asks for it.
	 */
	public function csrfMeta(): string
		{
		$secret = $this->formSecretPeek === null ? null : ($this->formSecretPeek)();

		if ($secret === null || $secret === '')
			{
			return '';
			}

		return '<meta name="csrf-token" content="' . bfm_e($secret) . '">';
		}

	/**
	 * @icon: an icon beside words, hidden from screen readers (Icons::svg).
	 * A quoted name was checked when the template compiled; a name from an
	 * expression is checked here.
	 */
	public function icon(string $name): string
		{
		if ($this->iconSprite === null)
			{
			throw new TemplateError('@icon used, but no icon sprite is set on the engine.');
			}

		return Icons::svg($this->iconSprite, $name);
		}

	// ------------------------------------------------------------- internals

	/**
	 * Path of the compiled PHP for a .tpl, compiling it first if needed.
	 */
	public function compiled(string $source): string
		{
		$stat = @stat($source);
		if ($stat === false)
			{
			throw new TemplateError('Template file vanished while rendering: ' . $source, $source);
			}

		$base   = sha1(str_replace('\\', '/', $source));
		$stamp  = sha1($stat['mtime'] . '|' . $stat['size'] . '|' . Compiler::VERSION);
		$target = $this->cacheDir . DIRECTORY_SEPARATOR . $base . '-' . substr($stamp, 0, 16) . '.php';

		if (is_file($target))
			{
			return $target;
			}

		$this->ensureCacheDir();

		$code = $this->compiler->compile((string) file_get_contents($source), $source);

		// Name the source at the end of the file (never the start: that would
		// shift every line number by one).
		$code .= '<?php /* compiled from ' . str_replace('*/', '* /', $source) . ' */ ?>';

		$tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

		if (@file_put_contents($tmp, $code, LOCK_EX) === false)
			{
			throw new TemplateError('Could not write to the template cache folder: ' . $this->cacheDir);
			}

		if (!@rename($tmp, $target))
			{
			@unlink($tmp);

			// Another request compiled the same file at the same moment and
			// won the rename. Its file is identical; use it.
			if (!is_file($target))
				{
				throw new TemplateError('Could not move a compiled template into place in ' . $this->cacheDir);
				}
			}

		// Remove compiles of older versions of this same source.
		foreach (glob($this->cacheDir . DIRECTORY_SEPARATOR . $base . '-*.php') ?: [] as $old)
			{
			if ($old !== $target)
				{
				@unlink($old);
				}
			}

		return $target;
		}

	private function ensureCacheDir(): void
		{
		if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir))
			{
			throw new TemplateError('Could not create the template cache folder: ' . $this->cacheDir);
			}

		if (!is_writable($this->cacheDir))
			{
			throw new TemplateError('The template cache folder is not writable: ' . $this->cacheDir);
			}
		}

	/**
	 * Runs a compiled template and returns its output.
	 *
	 * @param array<string,mixed> $data
	 */
	private function evaluate(string $compiled, string $source, array $data): string
		{
		$run = static function (string $__file, array $__data, Engine $__env): void
			{
			extract($__data, EXTR_SKIP);
			unset($__data);
			require $__file;
			};

		$level         = ob_get_level();
		$sectionsDepth = count($this->sectionStack);
		ob_start();

		try
			{
			$run($compiled, $data, $this);
			}
		catch (\Throwable $e)
			{
			while (ob_get_level() > $level)
				{
				ob_end_clean();
				}
			array_splice($this->sectionStack, $sectionsDepth);

			throw $this->asTemplateError($e, $compiled, $source);
			}

		// A section left open (only possible from hand-written PHP; the compiler
		// refuses an unclosed @section) leaves its buffer on top of ours.
		// Close it so our own buffer is the one returned.
		while (ob_get_level() > $level + 1)
			{
			ob_end_clean();
			}

		return (string) ob_get_clean();
		}

	/**
	 * Re-labels an error thrown by compiled code so it points at the .tpl.
	 * Compiled lines match source lines, so the line number carries over.
	 */
	private function asTemplateError(\Throwable $e, string $compiled, string $source): \Throwable
		{
		// Already labeled, or a deliberate HTTP answer (a 404 raised while
		// rendering must stay a 404, not become a 500).
		if ($e instanceof TemplateError || $e instanceof \Bfm\Core\Http\HttpException)
			{
			return $e;
			}

		if (self::samePath($e->getFile(), $compiled))
			{
			return new TemplateError(
				$e::class . ' in template ' . $source . ' line ' . $e->getLine() . ': ' . $e->getMessage(),
				$source,
				$e->getLine(),
				$e,
			);
			}

		// Thrown further in (a helper, a model): keep the original, but say
		// which template was rendering.
		return new TemplateError(
			$e::class . ' while rendering ' . $source . ': ' . $e->getMessage(),
			$e->getFile(),
			$e->getLine(),
			$e,
		);
		}

	/**
	 * Adds the shared values to a top-level render's data.
	 *
	 * @param array<string,mixed> $data already checked
	 * @return array<string,mixed>
	 */
	private function withShared(array $data): array
		{
		foreach ($this->shared as $name => $value)
			{
			if (array_key_exists($name, $data))
				{
				throw new TemplateError('Template data key "' . $name . '" is a shared value and cannot be passed by a page.');
				}
			$data[$name] = $value();
			}

		return $data;
		}

	/**
	 * @param array<array-key,mixed> $data
	 * @return array<string,mixed>
	 */
	private function checkData(array $data): array
		{
		foreach ($data as $key => $_)
			{
			if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1)
				{
				throw new TemplateError('Template data keys must be variable names; got "' . (string) $key . '".');
				}
			if (str_starts_with($key, '__') || $key === 'this')
				{
				throw new TemplateError('Template data key "' . $key . '" is reserved.');
				}
			}

		return $data;
		}

	private static function samePath(string $a, string $b): bool
		{
		return strtolower(str_replace('\\', '/', $a)) === strtolower(str_replace('\\', '/', $b));
		}
	}
