/* The site's checks of a theme, for the preview page (LOOK Part 7): core/Template/ThemeManifest::read(), ThemeTokens::check()
   and strayColors() and ThemeCheck's "follows" rule, in the same order and the same words. Every name, pair and limit
   comes from the PHP classes (data, written by build.php), so only the reading is written twice here; devstatus/scripts/look-p7-makers/parity
   compares the two on a few hundred broken themes. A rule changed in PHP is changed here too. The site has the last word:
   Access > Look runs the PHP ones. */
const ThemeMaker = (function () {
	'use strict';

	const VERSION = /^(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})$/;
	const PATH = /^[a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*(?:\/[a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*)*$/;
	const NAME = /^[a-z][a-z0-9_-]{0,49}$/;
	const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
	const has = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
	const letters = (s) => Array.from(s).length;
	const shown = (s) => { s = s.replace(/[\x00-\x1F\x7F]/g, '?'); return letters(s) > 40 ? Array.from(s).slice(0, 40).join('') + '...' : s; };
	const isText = (v, max) => typeof v === 'string' && v !== '' && letters(v) <= max && v.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '') === v && !/[\x00-\x1F\x7F]/.test(v);
	const compare = (a, b) => { const x = a.split('.').map(Number), y = b.split('.').map(Number); for (let i = 0; i < 3; i++) { if (x[i] !== y[i]) { return x[i] < y[i] ? -1 : 1; } } return 0; };

	/** theme.json's text. files: the paths in the theme's public folder. Returns {manifest, faults}. */
	function manifest(text, folder, files, data) {
		const refused = (f) => ({ manifest: null, faults: [f] });
		if (new TextEncoder().encode(text).length > 65536) { return refused('theme.json is larger than 64 KB.'); }
		if (text.startsWith('\uFEFF')) { text = text.slice(1); }
		let d;
		try { d = JSON.parse(text); } catch (e) { return refused('theme.json is not valid JSON (' + e.message + ').'); }
		if (!isObject(d)) { return refused('theme.json must be one object, { ... }, with the theme\'s fields.'); }
		const faults = [], names = data.four;

		for (const key of Object.keys(d)) {
			if (!data.fields.includes(key)) { faults.push('`' + shown(key) + '` is not a theme.json field. The fields are: ' + data.fields.join(', ') + '.'); }
		}
		const name = d.name;
		if (typeof name !== 'string' || !NAME.test(name)) {
			faults.push('`name` must be a lower-case letter, then lower-case letters, digits, _ and -, at most 50 (default).');
		} else if (name !== folder) {
			faults.push('`name` is `' + name + '`, and the theme\'s folder is named `' + shown(folder) + '`. They must be the same.');
		}
		for (const [field, max] of [['title', 80], ['description', 500], ['author', 200], ['licence', 100]]) {
			if (!isText(d[field], max)) {
				faults.push('`' + field + '` must be text of 1 to ' + max + ' characters, with no line breaks or other control characters, and no spaces at either end.');
			}
		}
		if (typeof d.version !== 'string' || !VERSION.test(d.version)) { faults.push('`version` must be this theme\'s version, as three whole numbers: "1.0.0".'); }
		if (typeof d.needs !== 'string' || !VERSION.test(d.needs)) {
			faults.push('`needs` must be the oldest BlueFusionMetrics this theme runs on, as three whole numbers: "' + data.version + '".');
		} else if (compare(d.needs, data.version) > 0) {
			faults.push('It needs BlueFusionMetrics ' + d.needs + ' or later; this site is ' + data.version + '.');
		}

		const pathFault = (path, types) => {
			const want = 'must be a path inside the theme\'s public folder (public/themes/<name>/), in lower-case letters, digits, _ - and dots, with / between folders, ending in .' + types.join(' or .');
			if (typeof path !== 'string' || path === '' || path.length > 200 || !PATH.test(path)) { return want + (typeof path === 'string' ? ' (it is `' + shown(path) + '`).' : '.'); }
			const m = path.match(/\.([^.\/]*)$/);
			if (!types.includes(m ? m[1].toLowerCase() : '')) { return want + ' (it is ' + path + ').'; }
			return files.includes(path) ? null : 'is ' + path + ', which is not in the theme\'s public folder.';
		};
		const lists = {};
		for (const [field, ext, required] of [['styles', 'css', true], ['scripts', 'js', false]]) {
			lists[field] = [];
			if (!has(d, field)) {
				if (required) { faults.push('`styles` must list the theme\'s stylesheets in the order they load, at least one: ["css/colors.css"].'); }
				continue;
			}
			const raw = d[field];
			if (!Array.isArray(raw) || (required && raw.length === 0) || raw.length > 40) {
				faults.push('`' + field + '` must be a list of ' + (required ? '1' : '0') + ' to 40 .' + ext + ' files in the theme\'s public folder, in the order they load: ["' + ext + '/one.' + ext + '"].');
				continue;
			}
			raw.forEach((path, n) => {
				const f = pathFault(path, [ext]);
				if (f !== null) { faults.push('`' + field + '` entry ' + (n + 1) + ' ' + f); }
				else if (lists[field].includes(path)) { faults.push('`' + field + '` names ' + path + ' twice.'); }
				else { lists[field].push(path); }
			});
		}
		if (typeof d.dark !== 'boolean') { faults.push('`dark` must be true or false: whether the theme\'s settings have a dark block.'); }
		const starts = has(d, 'starts') ? d.starts : data.starts[0];
		if (!data.starts.includes(starts)) { faults.push('`starts` must be one of "' + data.starts.join('", "') + '": how the theme looks for anyone who has not chosen Light or dark.'); }
		else if (starts === 'dark' && d.dark === false) { faults.push('`starts` is "dark", and `dark` is false: a theme starts dark only when its settings have a dark block.'); }
		if (d.picture !== undefined && d.picture !== null) {
			const f = pathFault(d.picture, ['png', 'jpg', 'jpeg', 'webp']);
			if (f !== null) { faults.push('`picture` ' + f); }
		}
		const arrangement = has(d, 'arrangement') ? d.arrangement : data.arrangements[0];
		if (!data.arrangements.includes(arrangement)) { faults.push('`arrangement` must be one of the arrangements this version has: "' + data.arrangements.join('", "') + '".'); }

		const follows = {}, rawFollows = has(d, 'follows') ? d.follows : {};
		const said = '`follows` must be an object naming, for any of "' + names.join('", "') + '", the theme\'s own color settings that go with that color, without "--bfm-", each once: {"buttons": ["own-pill"]}.';
		if (!isObject(rawFollows)) { faults.push(said); }
		else {
			const seen = {};
			for (const which of Object.keys(rawFollows)) {
				const list = rawFollows[which];
				let ok = names.includes(which) && Array.isArray(list) && list.length <= 60;
				for (const n of ok ? list : []) {
					ok = ok && typeof n === 'string' && n.length <= 60 && /^own(?:-[a-z0-9]+)+$/.test(n) && !has(seen, n);
					if (ok) { seen[n] = true; }
				}
				if (!ok) { faults.push(said); break; }
				follows[which] = list;
			}
		}
		if (has(d, 'colors')) {
			const c = d.colors;
			if (!isObject(c) || Object.keys(c).length !== names.length || !names.every((n) => typeof c[n] === 'string' && /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.test(c[n].trim()))) {
				faults.push('`colors` must be an object giving each of "' + names.join('", "') + '" a color written #rrggbb: the four the theme was drawn in.');
			}
		}
		if (has(d, 'paper')) {
			const c = isObject(d.paper) ? d.paper : {}, k = Object.keys(c);
			if (k.length !== 1 || !names.includes(k[0]) || typeof c[k[0]] !== 'number' || !(c[k[0]] > 0 && c[k[0]] <= 1)) {
				faults.push('`paper` must be an object naming one of "' + names.join('", "') + '", the color that tints the page, and how strongly, a number more than 0 and at most 1: {"menu": 0.4}.');
			}
		}
		if (faults.length) { return { manifest: null, faults: faults }; }
		return { manifest: { name: name, title: d.title, styles: lists.styles, scripts: lists.scripts, dark: d.dark, starts: starts, arrangement: arrangement, follows: follows, picture: d.picture || null }, faults: [] };
	}

	/* ---- the settings ------------------------------------------------- */

	const bare = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
	function matching(css, open) {
		let depth = 0;
		for (let k = open; k < css.length; k++) {
			if (css[k] === '{') { depth++; }
			else if (css[k] === '}' && --depth === 0) { return k; }
		}
		return css.length;
	}
	function norm(sel) {
		const s = sel.replace(/\s+/g, ' ').trim().replace(/'/g, '"');
		return s.startsWith('@') ? s : s.replace(/\s*([\[\]=()])\s*/g, '$1');
	}
	function declarations(body) {
		const out = {};
		for (const decl of body.split(';')) {
			const p = decl.indexOf(':');
			if (p < 0) { continue; }
			const name = decl.slice(0, p).trim();
			if (name.startsWith('--')) { out[name] = decl.slice(p + 1).replace(/\s+/g, ' ').trim(); }
		}
		return out;
	}
	function blocks(css) {
		css = bare(css);
		const out = { light: {}, dark: {}, device: {} };
		let i = 0;
		while (i < css.length) {
			const open = css.indexOf('{', i);
			if (open < 0) { break; }
			const selector = norm(css.slice(i, open)), close = matching(css, open), body = css.slice(open + 1, close);
			i = close + 1;
			if (selector.startsWith('@media')) {
				if (!/^@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)$/.test(selector)) { continue; }
				let j = 0;
				while (j < body.length) {
					const o = body.indexOf('{', j);
					if (o < 0) { break; }
					const inner = norm(body.slice(j, o)), c = matching(body, o);
					if (inner === ':root:not([data-bs-theme="light"])') { out.device = Object.assign({}, out.device, declarations(body.slice(o + 1, c))); }
					j = c + 1;
				}
				continue;
			}
			if (selector === ':root') {
				const all = declarations(body);
				for (const n of Object.keys(all)) { if (n.startsWith('--bfm-')) { out.light[n] = all[n]; } }
			} else if (selector === ':root[data-bs-theme="dark"]') { Object.assign(out.dark, declarations(body)); }
		}
		return out;
	}
	function rgba(value) {
		const m = value.trim().toLowerCase().match(/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/);
		if (!m) { return null; }
		let h = m[1];
		if (h.length === 3) { h = h.replace(/./g, '$&$&'); }
		const at = (n) => parseInt(h.slice(n, n + 2), 16);
		return [at(0), at(2), at(4), h.length === 8 ? at(6) / 255 : 1];
	}
	function luminance(c) {
		const f = (v) => { const s = v / 255; return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4); };
		return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
	}
	function ratio(a, b) { const x = luminance(a), y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }

	function ownPairs(names, data) {
		const out = [], shades = {}, set = new Set(names);
		for (const name of names) {
			const m = name.match(/^(--bfm-[a-z][a-z-]*)-[2-9]$/);
			if (m) { (shades[m[1]] = shades[m[1]] || []).push(name); }
		}
		for (const [fg, bg, min] of data.pairs) { for (const s of shades[bg] || []) { out.push([fg, s, min]); } }
		for (const name of names) {
			if (name.startsWith(data.onMenu) && !/-(ink|muted|link|bad)$/.test(name) && !set.has(name + '-ink')) {
				for (const on of ['--bfm-menu-bg', '--bfm-menu-here']) { for (const bg of [on].concat(shades[on] || [])) { out.push([name, bg, data.mark]); } }
			}
			const m = name.match(/^(--bfm-own-[a-z][a-z-]*)-ink$/);
			if (!m) { continue; }
			for (const words of ['ink', 'muted', 'link', 'bad']) {
				if (set.has(m[1] + '-' + words)) { for (const bg of (set.has(m[1]) ? [m[1]] : []).concat(shades[m[1]] || [])) { out.push([m[1] + '-' + words, bg, data.text]); } }
			}
		}
		return out;
	}

	/** under: the standard theme's sheets; own: the theme's. */
	function settings(under, own, dark, data) {
		const kinds = ['light', 'dark', 'device'], merged = { light: {}, dark: {}, device: {} }, mine = { light: {}, dark: {}, device: {} }, faults = [];
		for (const css of under) { const b = blocks(css); for (const k of kinds) { Object.assign(merged[k], b[k]); } }
		for (const css of own) { const b = blocks(css); for (const k of kinds) { Object.assign(merged[k], b[k]); Object.assign(mine[k], b[k]); } }
		const standard = new Set(data.colors.concat(data.shadows, data.sizes)), extra = [];
		for (const k of kinds) { for (const n of Object.keys(merged[k])) { if (n.startsWith('--bfm-') && rgba(merged[k][n]) !== null && !standard.has(n) && !extra.includes(n)) { extra.push(n); } } }

		if (dark) {
			for (const n of data.colors.concat(data.shadows, extra)) {
				if (has(mine.light, n) && !has(mine.dark, n)) {
					faults.push(n + ' is set in the theme\'s own light block (:root) but not in its dark block (:root[data-bs-theme="dark"]): in Dark it would keep '
						+ (extra.includes(n) ? 'the light one' : 'the default theme\'s ' + (has(merged.dark, n) ? merged.dark[n] : 'color'))
						+ '. A theme sets each color it changes in both blocks, and the same in the device block.');
				}
			}
		}
		for (const n of data.colors.concat(data.shadows, data.sizes, extra)) { if (!has(merged.light, n)) { faults.push(n + ' is not set in the light block (:root).'); } }
		if (dark) {
			for (const n of data.colors.concat(data.shadows, extra)) {
				if (!has(merged.dark, n)) {
					if (extra.includes(n)) { continue; }
					faults.push(n + ' is not set in the dark block (:root[data-bs-theme="dark"]).');
				} else if (merged.device[n] !== merged.dark[n]) {
					faults.push(n + ' is ' + merged.dark[n] + ' in the dark block and ' + (has(merged.device, n) ? merged.device[n] : 'not set')
						+ ' in the device block (:root:not([data-bs-theme="light"]) in the prefers-color-scheme: dark media query); the two must be the same.');
				}
			}
		}
		for (const mode of dark ? ['light', 'dark'] : ['light']) {
			const values = mode === 'light' ? merged.light : Object.assign({}, merged.dark);
			if (mode === 'dark') { for (const n of Object.keys(merged.light)) { if (!has(values, n)) { values[n] = merged.light[n]; } } }
			for (const n of Object.keys(values)) {
				if (/\b(var|color-mix|calc|env|attr|light-dark)\s*\(/i.test(values[n])) { faults.push(n + ' (' + mode + ') is ' + values[n] + ': a setting holds one plain value, not var(), calc() or color-mix().'); }
				else if ((data.colors.includes(n) || extra.includes(n)) && rgba(values[n]) === null) { faults.push(n + ' (' + mode + ') is ' + values[n] + ': a color is written #rgb, #rrggbb or #rrggbbaa.'); }
				else if (mode === 'light' && values[n] === '0' && data.sizes.includes(n)) { faults.push(n + ' is 0: write 0px. The stylesheets reckon with it, and a sum with a bare 0 in it is thrown away whole.'); }
			}
			for (const [fg, bg, min] of data.pairs.concat(ownPairs(Object.keys(values), data))) {
				const a = has(values, fg) ? rgba(values[fg]) : null, b = has(values, bg) ? rgba(values[bg]) : null;
				if (!a || !b || a[3] < 1 || b[3] < 1) { continue; }
				const r = ratio(a, b);
				if (r + 1e-9 < min) { faults.push(fg + ' ' + values[fg] + ' on ' + bg + ' ' + values[bg] + ' (' + mode + ') is ' + (Math.floor(r * 100) / 100).toFixed(2) + ' to 1; it needs ' + min.toFixed(1) + ' to 1.'); }
			}
		}
		return { faults: faults, light: merged.light, dark: mine.dark };
	}

	/** Colors written outside the settings blocks: ["line N: the color"]. */
	function strayColors(css) {
		const blank = (s) => s.replace(/[^\n]/g, ' ');
		let text = css.replace(/\/\*[\s\S]*?\*\//g, blank), offset = 0;
		const heads = /(@media\s*print\b[^{]*|@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)\s*|(?<![\w-]):root\s*(\[\s*data-bs-theme\s*=\s*["']dark["']\s*\])?\s*)\{/g;
		for (;;) {
			heads.lastIndex = offset;
			const m = heads.exec(text);
			if (!m) { break; }
			const open = m.index + m[0].length - 1, before = text.slice(0, m.index).trimEnd();
			if (m[0].trimStart().startsWith(':root') && before !== '' && !['}', '{', ';'].includes(before.slice(-1))) { offset = open + 1; continue; }
			const close = matching(text, open);
			text = text.slice(0, m.index) + blank(text.slice(m.index, close + 1)) + text.slice(close + 1);
			offset = close + 1;
		}
		const out = [], find = /#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color-mix)\s*\(|(?<![\w-])(?:white|black)(?![\w-])/g;
		for (const m of text.matchAll(find)) { out.push('line ' + (text.slice(0, m.index).split('\n').length) + ': ' + m[0].replace(/[( ]+$/, '')); }
		return out;
	}

	/**
	 * Everything that keeps a theme from being chosen on a site. files: path in the public folder => text (a .css) or null
	 * (anything else). data: see build.php.
	 */
	function check(json, folder, files, data) {
		const read = manifest(json, folder, Object.keys(files), data);
		if (read.manifest === null) { return { manifest: null, faults: read.faults.map((f) => 'themes/' + folder + '/theme.json: ' + f) }; }
		const m = read.manifest, pre = 'themes/' + folder + ' settings: ', under = data.sheets[m.arrangement].map((s) => data.css[s]);
		const s = settings(under, m.styles.map((p) => files[p] || ''), m.dark, data), faults = s.faults;
		for (const which of Object.keys(m.follows)) {
			for (const n of m.follows[which]) {
				if (rgba(s.light['--bfm-' + n] || '') === null) { faults.push('theme.json\'s "follows" says ' + n + ' goes with "' + which + '", and no stylesheet of the theme sets --bfm-' + n + ' to a color'); }
			}
		}
		for (const path of Object.keys(files).filter((p) => /\.css$/i.test(p) && !('/' + p).includes('/vendor/')).sort()) {
			for (const p of strayColors(files[path] || '')) { faults.push('public/themes/' + folder + '/' + path + ' ' + p + ' is a color outside the settings: use a setting (THEMES.md lists them)'); }
		}
		return { manifest: m, faults: faults.map((f) => pre + f), dark: s.dark };
	}

	return { check: check, blocks: blocks };
}());

if (typeof module !== 'undefined') { module.exports = ThemeMaker; }
