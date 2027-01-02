/* The preview page itself (LOOK Part 7): reads a theme's folder from the maker's own disk (nothing is sent anywhere), draws the
   site's pages in it in frames, and says what the site would say of it (check.js). */
(function () {
	'use strict';
	const data = JSON.parse(document.getElementById('data').textContent), $ = (id) => document.getElementById(id);
	const allSaid = $('all-said').textContent;
	let themes = {}, name = '', live = null, stamp = '', last = null, drawn = 0;

	const TYPES = { woff2: 'font/woff2', woff: 'font/woff', ttf: 'font/ttf', otf: 'font/otf', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', webp: 'image/webp', gif: 'image/gif', svg: 'image/svg+xml' };
	const ending = (p) => (p.match(/\.([^.\/]+)$/) || ['', ''])[1].toLowerCase();

	/* ---- reading ------------------------------------------------------ */

	// Every theme in a list of [path, File]: {name: {json, files: {path in the public folder: text or null}, raw: {path: File}, other: [paths]}}
	async function sort(list) {
		const out = {}, want = /(?:^|\/)(public\/)?themes\/([^\/]+)\/(.+)$/;
		for (const [path, file] of list) {
			const m = path.match(want);
			if (!m) { continue; }
			const t = out[m[2]] = out[m[2]] || { json: null, files: {}, raw: {}, other: [] };
			if (m[1]) {
				t.files[m[3]] = ending(m[3]) === 'css' ? await file.text() : null;
				t.raw[m[3]] = file;
			} else if (m[3] === 'theme.json') { t.json = await file.text(); }
			else { t.other.push(m[3]); }
		}
		for (const n of Object.keys(out)) { if (out[n].json === null) { delete out[n]; } }
		return out;
	}

	async function walk(dir, path, depth, out) {
		for await (const h of dir.values()) {
			const p = path + h.name;
			if (h.kind === 'file') { if (/(^|\/)themes\/[^\/]+\/./.test(p)) { out.push([p, await h.getFile()]); } }
			else if (depth < 9 && (/(^|\/)themes(\/|$)/.test(p) || depth < 3) && !/(^|\/)(\.git|node_modules|core|storage)$/.test(p)) { await walk(h, p + '/', depth + 1, out); }
		}
		return out;
	}
	const stampOf = (list) => list.map(([p, f]) => p + f.size + '.' + f.lastModified).sort().join('|');

	async function take(list, from) {
		const found = await sort(list), names = Object.keys(found).sort();
		if (!names.length) {
			$('report').className = 'report bad';
			$('verdict').textContent = 'There is no theme in ' + from;
			$('why').textContent = 'Choose the outer folder, the one that holds the two folders "themes" and "public", as the starter theme my-theme does. The pages below still show the theme that was here before.';
			for (const id of ['faults', 'device', 'notes', 'all-list']) { $(id).hidden = true; }
			return false;
		}
		themes = found;
		$('which').replaceChildren(...names.map((n) => new Option(n, n)));
		$('which').hidden = names.length < 2;
		if (!themes[name]) { name = names[0]; }
		$('which').value = name;
		await draw();
		return true;
	}

	$('choose').addEventListener('click', async () => {
		if (!window.showDirectoryPicker) { $('folder').click(); return; }
		let dir;
		try { dir = await window.showDirectoryPicker({ id: 'bfm-theme' }); }
		catch (e) { if (e.name !== 'AbortError') { $('folder').click(); } return; }
		const list = await walk(dir, dir.name + '/', 0, []);
		if (await take(list, '"' + dir.name + '"')) { live = dir; stamp = stampOf(list); }
	});
	$('folder').addEventListener('change', async () => {
		const list = [...$('folder').files].map((f) => [f.webkitRelativePath, f]);
		$('folder').value = '';
		if (list.length) { live = null; await take(list, 'that folder'); }
	});
	$('which').addEventListener('change', () => { name = $('which').value; draw(); });

	// Where the browser can go on reading the folder (Chrome, Edge), a saved file is drawn by itself.
	(async function watch() {
		try {
			if (live && !document.hidden) {
				const list = await walk(live, live.name + '/', 0, []), now = stampOf(list);
				if (live && now !== stamp) { stamp = now; await take(list, '"' + live.name + '"'); }
			}
		} catch (e) { /* a file being saved, or the folder moved: the next turn reads it */ }
		setTimeout(watch, 1000);
	}());

	/* ---- a theme as stylesheets a frame can hold ------------------------- */

	const asData = (file, type) => new Promise((ok, no) => { const r = new FileReader(); r.onload = () => ok(String(r.result).replace(/^data:[^;,]*/, 'data:' + type)); r.onerror = no; r.readAsDataURL(file); });

	async function sheet(theme, path, missing) {
		const css = (theme.files[path] || '').replace(/\/\*[^]*?\*\//g, ''), found = [...css.matchAll(/url\(\s*(["']?)([^"')]+)\1\s*\)/g)];
		let out = '', at = 0;
		for (const m of found) {
			out += css.slice(at, m.index); at = m.index + m[0].length;
			if (/^(data:|#)/.test(m[2])) { out += m[0]; continue; }
			let real = null;
			if (!/^([a-z]+:|\/)/i.test(m[2])) {
				const parts = path.split('/').slice(0, -1);
				for (const s of m[2].split(/[?#]/)[0].split('/')) { if (s === '..') { parts.pop(); } else if (s !== '.') { parts.push(s); } }
				real = parts.join('/');
			}
			if (real && theme.raw[real]) { out += 'url("' + await asData(theme.raw[real], TYPES[ending(real)] || 'application/octet-stream') + '")'; }
			else { missing.push([path, m[2], real]); out += 'url("data:,")'; }
		}
		return out + css.slice(at);
	}

	function notes(theme, missing) {
		const out = [], declared = {}, known = new Set(data.colors.concat(data.shadows, data.sizes));
		if (!Object.keys(theme.files).length) { return ['There is no folder public/themes/' + name + ' in what you chose. Either that folder has another name, or you chose a folder too far in: choose the outer one, which holds both "themes" and "public".']; }
		const css = Object.keys(theme.files).filter((p) => theme.files[p] !== null && !('/' + p).includes('/vendor/')).map((p) => [p, theme.files[p].replace(/\/\*[^]*?\*\//g, '')]);
		const real = (n) => known.has(n) || n.startsWith('--bfm-own-') || (/-[2-9]$/.test(n) && known.has(n.slice(0, -2)));
		for (const [, text] of css) { for (const m of text.matchAll(/(--bfm-[\w-]+)\s*:/g)) { declared[m[1]] = true; } }
		for (const [p, text] of css) {
			for (const n of new Set([...text.matchAll(/--bfm-[\w-]+/g)].map((m) => m[0]))) {
				if (!real(n)) { out.push(p + ' names ' + n + ', and there is no such setting. Is it misspelled? One of your own begins --bfm-own-.'); }
				else if (!known.has(n) && !declared[n]) { out.push(p + ' uses ' + n + ', and nothing in the theme gives it a color.'); }
			}
			if (/outline(-style|-width)?\s*:\s*(none|0)/.test(text)) { out.push(p + ' takes an outline away. People who cannot use a mouse see by it where they are.'); }
			if (/content\s*:\s*(["'])(?:(?!\1)[^\\]|\\.)*[a-z]{2}/i.test(text.replace(/content\s*:\s*(["'])\\[0-9a-f]+\s*\1/gi, ''))) { out.push(p + ' writes words into a page with "content". A site may be in another language.'); }
			if (/:\s*(--side-line\s*:\s*)?0\s*;/.test((text.match(/--side-(line|gap|head)\s*:\s*0\s*;/) || [''])[0])) { out.push(p + ' sets a --side- measure to 0: write 0px, or the sums the site does with it fail.'); }
		}
		const all = Object.keys(theme.files).map((p) => 'public/themes/' + name + '/' + p).concat(theme.other.map((p) => 'themes/' + name + '/' + p));
		const code = all.filter((p) => /\.(php\d?|phtml|phar|js|mjs|html?|tpl|cgi|pl|py|sh|htaccess|svg)$/i.test(p));
		if (code.length) { out.push('These files hold code, or may: ' + code.join(', ') + '. A theme for others is theme.json, stylesheets, fonts and pictures (PNG, JPEG or WebP), and its license.'); }
		for (const [p, asked, real] of missing) {
			out.push(p + ' asks for ' + asked + (real === null ? ', which is not in the theme\'s own folder. The site loads nothing from another address: put the file in the theme.' : ', and there is no ' + real + ' in the theme.'));
		}
		for (const [p, text] of css) { if (/@import\b/.test(text)) { out.push(p + ' uses @import: name that stylesheet in theme.json\'s "styles" instead.'); } }
		const left = name === data.starter ? [] : ["Your name", "My theme", "Your license"].filter((w) => (theme.json || '').includes('"' + w + '"'));
		if (left.length) { out.push('theme.json still says ' + left.map((w) => '"' + w + '"').join(' and ') + '.'); }
		if (Object.keys(theme.files).some((p) => /\.(woff2?|ttf|otf)$/i.test(p)) && !all.some((p) => /(licen[cs]e|ofl|copying)[^\/]*$/i.test(p))) { out.push('It brings a font and no license for it: put the font\'s license file beside it.'); }
		return out;
	}

	/* ---- drawing ------------------------------------------------------- */

	const value = (n) => document.querySelector('input[name=' + n + ']:checked').value;
	const SIZES = { computer: [1366, 900], tablet: [800, 1000], phone: [360, 760] };

	function page(key, arrangement) {
		let body = data.pages[key === 'parts' ? arrangement + '-files' : arrangement + '-' + key];
		if (key === 'parts') { body = [body[0], body[1].replace(/<main[^]*<\/main>/, () => data.parts[arrangement])]; }
		return body;
	}
	function html(key, look) {
		const t = last, body = page(key, t.arrangement);
		const css = data.sheets[t.arrangement].map((s) => data.css[s]).concat(t.css).map((c) => '<style>' + c.replace(/<\/(?=style)/gi, '<\\/') + '</style>').join('');
		return '<!doctype html><html lang="en" data-bs-theme="' + look + '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' + css
			+ '</head><body class="' + body[0] + '">' + data.sprite + body[1] + '</body></html>';
	}
	function frame(key, look, w, h) {
		const f = document.createElement('iframe');
		f.setAttribute('sandbox', 'allow-same-origin');
		f.title = look === 'dark' ? 'The page in Dark' : 'The page in Light';
		f.style.width = w + 'px'; f.style.height = h + 'px';
		f.srcdoc = html(key, look);
		return f;
	}

	async function draw() {
		const me = ++drawn, theme = themes[name], r = ThemeMaker.check(theme.json, name, theme.files, data), missing = [];
		const m = r.manifest || guess(theme), css = [];
		for (const p of name === 'default' ? [] : m.styles) { css.push(await sheet(theme, p, missing)); }
		if (me !== drawn) { return; }
		last = { arrangement: m.arrangement, dark: m.dark, css: css };

		$('showing').replaceChildren('Showing ', Object.assign(document.createElement('strong'), { textContent: m.title || name }),
			theme.starter ? ', the starter theme. Copy it, then choose your copy.' : live ? '. It is drawn again each time you save a file.' : '. After you save a file, choose the folder again to see the change.');
		const n = theme.starter ? [] : notes(theme, missing);
		$('report').className = 'report' + (r.faults.length ? ' bad' : n.length ? ' some' : '');
		$('verdict').textContent = r.faults.length === 0 ? 'The site would accept this theme' : r.faults.length === 1 ? 'The site would refuse this theme: 1 fault' : 'The site would refuse this theme: ' + r.faults.length + ' faults';
		$('why').textContent = r.faults.length === 0 ? 'Its theme.json reads, every setting is there for Light and Dark, and words in its colors can be read.' : 'Each line says what is wrong and where. Mend the first and look again: one mistake often makes several.';
		$('faults').replaceChildren(...r.faults.map(li));
		$('faults').hidden = r.faults.length === 0;
		$('device').hidden = !(r.dark && r.faults.some((f) => f.includes('device block')));
		$('notes').hidden = n.length === 0; $('notes-list').replaceChildren(...n.map(li));
		$('all-list').hidden = true; $('all-said').textContent = allSaid;
		$('copy-device').onclick = () => copy('@media (prefers-color-scheme: dark) {\n  :root:not([data-bs-theme="light"]) {\n' + Object.keys(r.dark).map((k) => '    ' + k + ': ' + r.dark[k] + ';').join('\n') + '\n  }\n}\n');
		show();
	}
	const li = (t) => Object.assign(document.createElement('li'), { textContent: t });

	// A theme whose theme.json is faulty is still drawn as far as it can be.
	function guess(theme) {
		let d = {};
		try { d = JSON.parse(theme.json); } catch (e) { /* said in the list */ }
		const styles = Array.isArray(d && d.styles) ? d.styles.filter((p) => typeof p === 'string' && theme.files[p]) : Object.keys(theme.files).filter((p) => ending(p) === 'css' && !p.includes('vendor/')).sort();
		return { title: d && typeof d.title === 'string' ? d.title : '', styles: styles, dark: !d || d.dark !== false, arrangement: d && data.arrangements.includes(d.arrangement) ? d.arrangement : data.arrangements[0] };
	}

	async function copy(text) {
		const b = $('copy-device'), was = b.textContent;
		try { await navigator.clipboard.writeText(text); b.textContent = 'Copied'; }
		catch (e) {
			const t = Object.assign(document.createElement('textarea'), { value: text });
			document.body.append(t); t.select(); b.textContent = document.execCommand('copy') ? 'Copied' : 'The browser refused to copy'; t.remove();
		}
		setTimeout(() => { b.textContent = was; }, 2000);
	}

	let was = '';
	function show() {
		const key = value('page'), width = value('width'), [w, h] = SIZES[width], pick = value('look');
		const looks = pick === 'both' ? ['light', 'dark'] : [pick];
		const at = [...document.querySelectorAll('.view')].map((v) => { const f = v.querySelector('iframe'); return f.contentWindow ? f.contentWindow.scrollY : 0; });
		const same = was === key + width;
		was = key + width;
		$('views').replaceChildren(...looks.map((look, i) => {
			const v = document.createElement('div'), pane = document.createElement('div'), f = frame(key, look, w, h);
			v.className = 'view' + (width === 'computer' ? '' : ' phone'); pane.className = 'pane';
			v.append(Object.assign(document.createElement('h2'), { textContent: look === 'light' ? 'Light' : last.dark ? 'Dark' : 'Dark (this theme has no dark colors of its own: these are the standard look\'s)' }), pane);
			pane.append(f);
			f.addEventListener('load', () => { point(f); f.contentWindow.scrollTo(0, same ? at[i] || 0 : 0); });
			return v;
		}));
		fit();
	}
	function fit() {
		for (const pane of document.querySelectorAll('.pane')) {
			const f = pane.firstElementChild, w = parseFloat(f.style.width), phone = pane.parentElement.classList.contains('phone');
			if (phone) { pane.style.width = (w + 2) + 'px'; continue; }
			const s = Math.min(1, (pane.parentElement.clientWidth - 2) / w);
			f.style.transform = 'scale(' + s + ')'; pane.style.height = (parseFloat(f.style.height) * s + 2) + 'px'; pane.style.width = (w * s + 2) + 'px';
		}
	}
	window.addEventListener('resize', fit);

	/* ---- names under the pointer ------------------------------------------ */

	function point(f) {
		const doc = f.contentDocument, line = $('names-line');
		let on = null;
		doc.addEventListener('click', (e) => { if (e.target.closest('a')) { e.preventDefault(); } });
		doc.addEventListener('submit', (e) => e.preventDefault());
		doc.addEventListener('mouseover', (e) => {
			if (!$('names').checked) { return; }
			const found = [];
			let first = null;
			for (let el = e.target; el && el !== doc.documentElement; el = el.parentElement) {
				const names = [...el.classList].filter((c) => data.parts_names[c]);
				if (names.length) { first = first || el; found.push(...names); }
				if (found.length > 4) { break; }
			}
			if (on) { on.style.outline = ''; }
			on = first;
			if (on) { on.style.outline = '2px dashed #d6336c'; }
			line.replaceChildren();
			found.slice(0, 5).forEach((c, i) => {
				if (i) { line.append(Object.assign(document.createElement('span'), { className: 'sep', textContent: 'in' })); }
				line.append(Object.assign(document.createElement('code'), { textContent: '.' + c }), i === 0 ? ' ' + data.parts_names[c] : '');
			});
			if (!found.length) { line.textContent = 'Nothing here has a name you may count on.'; }
		});
		doc.addEventListener('mouseleave', () => { if (on) { on.style.outline = ''; on = null; } });
	}
	$('names').addEventListener('change', () => {
		$('names-line').hidden = !$('names').checked; $('names-line').textContent = 'Point at anything on the page below.';
		if (!$('names').checked) { show(); }
	});

	/* ---- every page as it is drawn ------------------------------------------ */

	$('all').addEventListener('click', async () => {
		const box = document.createElement('div'), out = new Map(), keys = Object.keys(data.titles), me = drawn;
		box.style.cssText = 'position:fixed;left:-5000px;top:0;visibility:visible'; document.body.append(box);
		$('all').disabled = true;
		let n = 0, words = 0;
		for (const key of keys) {
			for (const width of Object.keys(SIZES)) {
				const f = frame(key, 'light', SIZES[width][0], SIZES[width][1]);
				await new Promise((ok) => { f.addEventListener('load', ok, { once: true }); box.replaceChildren(f); });
				const win = f.contentWindow, doc = f.contentDocument;
				doc.querySelectorAll('*').forEach((e) => { if (e.style) { e.style.transition = 'none'; } });
				if (width !== 'computer') { const d = doc.querySelector('details.site-menu'); if (d) { d.open = true; } }
				for (const look of ['light', 'dark']) {
					doc.documentElement.dataset.bsTheme = look;
					const r = measure(win), at = [data.titles[key], look === 'dark' ? 'Dark' : 'Light', width];
					const add = (what) => { const w = out.get(what) || [new Set(), new Set(), new Set()]; at.forEach((x, i) => w[i].add(x)); out.set(what, w); };
					words += r.words;
					for (const l of r.low) { add((l[2] ? '.' + l[2] + ', such as ' : '') + '"' + l[1] + '": ' + l[4] + ' on ' + l[5] + ' is ' + l[0] + ' to 1, and needs ' + l[3]); }
					if (r.wide > 0) { add('The page is wider than the window' + (r.who ? ', by .' + r.who : '')); }
					for (const g of r.gone) { add(g + ' cannot be seen'); }
				}
				$('all-said').textContent = 'Reading ' + (++n) + ' of ' + (keys.length * Object.keys(SIZES).length) + '...';
				await new Promise((ok) => setTimeout(ok));
			}
		}
		box.remove(); $('all').disabled = false;
		if (me !== drawn) { $('all-said').textContent = 'The theme changed while it was read: check again.'; return; }
		const some = (s, all, every) => s.size === all ? every : [...s].join(', '), list = [...out].map(([what, [p, l, w]]) => what + ' (' + [some(p, keys.length, 'every page'), some(l, 2, 'Light and Dark'), some(w, Object.keys(SIZES).length, 'every width')].join('; ') + ')');
		if (list.length && !$('report').classList.contains('bad')) { $('report').className = 'report some'; }
		$('all-said').textContent = list.length ? list.length + (list.length === 1 ? ' thing to mend.' : ' things to mend.') : 'Every word on every page can be read (' + words + ' read), and nothing is wider than the window.';
		$('all-list').hidden = !list.length; $('all-list').replaceChildren(...list.map(li));
	});

	function measure(win) {
		const doc = win.document, G = (e) => win.getComputedStyle(e);
		const P = (s) => { const m = (s.match(/[\d.]+/g) || [0, 0, 0, 0]).map(Number); return [m[0], m[1], m[2], m.length > 3 ? m[3] : 1]; };
		const L = (c) => { const f = (v) => { v /= 255; return v <= .03928 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4); }; return .2126 * f(c[0]) + .7152 * f(c[1]) + .0722 * f(c[2]); };
		const over = (t, u) => [0, 1, 2].map((i) => t[i] * t[3] + u[i] * (1 - t[3])).concat(1);
		const once = (l) => { const m = {}; for (const c of l) { m[c.map(Math.round).join()] = c; } return Object.values(m); };
		const memo = new Map();
		const inside = (a, b) => { if (!b || !b.checkVisibility()) { return false; } const x = a.getBoundingClientRect(), y = b.getBoundingClientRect(); return x.top + x.height / 2 > y.top && x.left < y.right && x.left >= y.left; };
		// Every color that may lie behind e: each end of each gradient, one laid over the other.
		const back = (e) => {
			if (!e) { return [[255, 255, 255, 1]]; }
			if (memo.has(e)) { return memo.get(e); }
			const s = G(e);
			let u;
			if (s.display === 'contents' && e.parentElement) { u = back(e.parentElement); memo.set(e, u); return u; }
			if (e.matches('.site-name') && +s.zIndex > 0 && inside(e, doc.querySelector('.side-menu'))) { u = back(doc.querySelector('.side-menu')); }
			else { u = back(s.position === 'fixed' ? doc.body : e.matches('.side-on > .side-count') ? e.parentElement.querySelector(':scope > a') : e.parentElement); }
			const c = P(s.backgroundColor);
			if (c[3] > 0) { u = c[3] >= .99 ? [c] : u.map((x) => over(c, x)); }
			if (s.backgroundImage !== 'none') { // but not a thin strip or a small mark drawn with one
				const g = s.backgroundImage.split(/,\s*(?=(?:repeating-)?(?:linear|radial|conic)-gradient|url\()/).filter((x) => /gradient/.test(x)), clip = s.backgroundClip.split(', '), size = s.backgroundSize.split(', ');
				for (let i = g.length - 1; i >= 0; i--) {
					if ((clip[i] === 'border-box' && clip.includes('padding-box')) || /(^| )(\d|1[0-2])(\.\d+)?px( |$)/.test(size[i] || '') || /^[1-5]?\dpx [1-5]?\dpx$/.test(size[i] || '')) { continue; }
					const st = (g[i].match(/rgba?\([^)]*\)/g) || []).map(P);
					if (!st.length) { continue; }
					u = once(st.flatMap((x) => x[3] >= .99 ? [x] : u.map((y) => over(x, y))).concat(st.every((x) => x[3] >= .99) ? [] : u));
				}
			}
			if (u.length > 12) { u = u.sort((x, y) => L(x) - L(y)).filter((_, i, l) => i < 6 || i >= l.length - 6); }
			memo.set(e, u);
			return u;
		};
		const low = [], seen = new Set(), walker = doc.createTreeWalker(doc.body, 4);
		let n, words = 0;
		while ((n = walker.nextNode())) {
			if (!n.data.trim()) { continue; }
			const e = n.parentElement;
			if (e.closest('svg,.visually-hidden,.skip-link,[disabled],option,script,style,.site-search button span') || !e.checkVisibility({ visibilityProperty: true, opacityProperty: true })) { continue; }
			const r = doc.createRange(); r.selectNodeContents(n);
			const b = r.getBoundingClientRect();
			if (b.width < 2 || b.height < 2) { continue; }
			const s = G(e), a = P(s.color);
			if (a[3] < 1) { continue; }
			words++;
			const x = L(a), q = Math.min(...back(e).map((g) => { const y = L(g); return (Math.max(x, y) + .05) / (Math.min(x, y) + .05); })), big = parseFloat(s.fontSize) >= 24 || (parseFloat(s.fontSize) >= 18.66 && +s.fontWeight >= 700), need = big ? 3 : 4.5;
			if (q < need - .005) {
				const cls = e.closest('[class]') ? e.closest('[class]').classList[0] : '', id = cls + s.color;
				if (!seen.has(id) && low.length < 8) { seen.add(id); const hex = (c) => '#' + c.slice(0, 3).map((v) => Math.round(v).toString(16).padStart(2, '0')).join(''), worst = back(e).sort((g, h) => Math.abs(L(g) - x) - Math.abs(L(h) - x))[0]; low.push([q.toFixed(2), n.data.trim().slice(0, 30), cls, need, hex(a), hex(worst)]); }
			}
		}
		const root = doc.documentElement, wide = root.scrollWidth - root.clientWidth;
		let who = '';
		if (wide > 0) { for (const e of doc.querySelectorAll('body *')) { if (e.getBoundingClientRect().right > root.clientWidth + 1 && e.checkVisibility() && e.classList[0] && !e.closest('.table-responsive')) { who = e.classList[0]; break; } } }
		const gone = [];
		for (const [sel, what] of [['main h1, .page-title h1, .project-head h1', 'the page\'s title'], ['.site-bar .site-name', 'the site\'s name'], ['.arranged-side .side-menu', 'the menu'], ['main button.btn-primary', 'the main button'], ['.site-user a[href], .side-me a[href]', 'the way to your account and Log out'], ['main input:not([type=checkbox]):not([type=radio]):not([type=file])', 'a field']]) {
			const all = [...doc.querySelectorAll(sel)].filter((e) => !e.closest('main details:not([open])'));
			if (all.length && !all.some((e) => { const b = e.getBoundingClientRect(); return e.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && b.width > 3 && b.height > 3 && b.right > 0 && b.bottom > -4000 && b.left < root.clientWidth; })) { gone.push(what); }
		}
		return { low: low, wide: Math.max(0, wide), who: who, gone: gone, words: words };
	}

	/* ---- start: the starter theme ---------------------------------------- */

	$('pages').append(...Object.keys(data.titles).map((k, i) => {
		const l = document.createElement('label'), r = Object.assign(document.createElement('input'), { type: 'radio', name: 'page', value: k, checked: i === 1 });
		l.append(r, data.titles[k]);
		return l;
	}));
	for (const id of ['pages', 'looks', 'widths']) { $(id).addEventListener('change', show); }
	name = data.starter;
	themes = { [name]: { json: data.start.json, files: data.start.files, raw: {}, other: [], starter: true } };
	draw();
}());
