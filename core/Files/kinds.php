<?php
declare(strict_types=1);

/**
 * Which files may be uploaded (C4 Q6, F2, F2b, F4b, F5). Data, not code,
 * as core-permissions.php. Read only by FileKindRules.
 *
 * starting  On for every site; an admin may switch one off. Per ending:
 *             group  heading on the Settings page
 *             type   Content-Type sent (never the uploader's)
 *             show   'picture' (shown, redrawn), 'audio', 'video' (played,
 *                    with a download link) or 'download'
 *             check  the content check FileIntake runs (§4 step 6)
 *             originals_only  HEIC: cannot be redrawn, so the stored file
 *                    is the original and follows the originals rule (§7)
 *
 * warning   An admin may add each entry, after a serious warning and a
 *           second confirm. 'endings' entries are added one ending at a
 *           time (kind_key 'exe'); 'case' entries are found by the content
 *           check and added whole (kind_key 'case:office-macros'), and
 *           their 'endings' come with them.
 *
 * refuse    Nobody can add these, and the Settings page cannot reach them
 *           (F2b B): server-side kinds, and Windows files that act without
 *           being opened. Any ending in the name counts ("report.php.pdf").
 *
 * An ending is lower case ASCII letters, digits and hyphens, at most 20
 * characters, starting with a letter or digit (FileKindRules::ENDING).
 */
return [
	'starting' => [
		// Pictures shown in the page, after redrawing (Q8 C)
		'jpg'  => ['group' => 'Pictures', 'type' => 'image/jpeg', 'show' => 'picture', 'check' => 'picture:jpeg'],
		'jpeg' => ['group' => 'Pictures', 'type' => 'image/jpeg', 'show' => 'picture', 'check' => 'picture:jpeg'],
		'png'  => ['group' => 'Pictures', 'type' => 'image/png',  'show' => 'picture', 'check' => 'picture:png'],
		'gif'  => ['group' => 'Pictures', 'type' => 'image/gif',  'show' => 'picture', 'check' => 'picture:gif'],
		'webp' => ['group' => 'Pictures', 'type' => 'image/webp', 'show' => 'picture', 'check' => 'picture:webp'],

		// Pictures, other: downloaded, not redrawn
		'tif'  => ['group' => 'Pictures, other', 'type' => 'image/tiff',                'show' => 'download', 'check' => 'finfo:image/tiff'],
		'tiff' => ['group' => 'Pictures, other', 'type' => 'image/tiff',                'show' => 'download', 'check' => 'finfo:image/tiff'],
		'psd'  => ['group' => 'Pictures, other', 'type' => 'image/vnd.adobe.photoshop', 'show' => 'download', 'check' => 'finfo:image/vnd.adobe.photoshop'],
		// Illustrator since CS saves PDF inside; older ones are PostScript,
		// which the warning list covers, so the PDF check refuses them.
		'ai'   => ['group' => 'Pictures, other', 'type' => 'application/pdf',           'show' => 'download', 'check' => 'pdf'],

		// Phone pictures (F5 B)
		'heic' => ['group' => 'Phone pictures', 'type' => 'image/heic', 'show' => 'download', 'check' => 'heic', 'originals_only' => true],
		'heif' => ['group' => 'Phone pictures', 'type' => 'image/heif', 'show' => 'download', 'check' => 'heic', 'originals_only' => true],

		// Audio (Q13 B: played)
		'mp3'  => ['group' => 'Audio', 'type' => 'audio/mpeg', 'show' => 'audio', 'check' => 'finfo:audio/mpeg'],
		'm4a'  => ['group' => 'Audio', 'type' => 'audio/mp4',  'show' => 'audio', 'check' => 'mp4box'],
		'aac'  => ['group' => 'Audio', 'type' => 'audio/aac',  'show' => 'audio', 'check' => 'finfo:audio/aac,audio/x-hx-aac-adts'],
		'ogg'  => ['group' => 'Audio', 'type' => 'audio/ogg',  'show' => 'audio', 'check' => 'finfo:audio/ogg,application/ogg'],
		'oga'  => ['group' => 'Audio', 'type' => 'audio/ogg',  'show' => 'audio', 'check' => 'finfo:audio/ogg,application/ogg'],
		'opus' => ['group' => 'Audio', 'type' => 'audio/ogg',  'show' => 'audio', 'check' => 'finfo:audio/ogg,application/ogg'],
		'wav'  => ['group' => 'Audio', 'type' => 'audio/wav',  'show' => 'audio', 'check' => 'finfo:audio/wav,audio/x-wav,audio/vnd.wave'],
		'flac' => ['group' => 'Audio', 'type' => 'audio/flac', 'show' => 'audio', 'check' => 'finfo:audio/flac,audio/x-flac'],

		// Video (Q13 B: played, with a download link; F7 B location blanked)
		'mp4'  => ['group' => 'Video', 'type' => 'video/mp4',       'show' => 'video', 'check' => 'mp4box'],
		'm4v'  => ['group' => 'Video', 'type' => 'video/mp4',       'show' => 'video', 'check' => 'mp4box'],
		'mov'  => ['group' => 'Video', 'type' => 'video/quicktime', 'show' => 'video', 'check' => 'mp4box'],
		'webm' => ['group' => 'Video', 'type' => 'video/webm',      'show' => 'video', 'check' => 'finfo:video/webm,audio/webm'],

		// Documents
		'pdf'  => ['group' => 'Documents', 'type' => 'application/pdf',           'show' => 'download', 'check' => 'pdf'],
		'txt'  => ['group' => 'Documents', 'type' => 'text/plain',                'show' => 'download', 'check' => 'text'],
		'csv'  => ['group' => 'Documents', 'type' => 'text/csv',                  'show' => 'download', 'check' => 'text'],
		'tsv'  => ['group' => 'Documents', 'type' => 'text/tab-separated-values', 'show' => 'download', 'check' => 'text'],
		'md'   => ['group' => 'Documents', 'type' => 'text/markdown',             'show' => 'download', 'check' => 'text'],

		// Office (F4b: macros and dangerous embedded objects refused unless added)
		'docx' => ['group' => 'Office', 'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',   'show' => 'download', 'check' => 'ooxml:word'],
		'xlsx' => ['group' => 'Office', 'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',         'show' => 'download', 'check' => 'ooxml:excel'],
		'pptx' => ['group' => 'Office', 'type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'show' => 'download', 'check' => 'ooxml:powerpoint'],
		'doc'  => ['group' => 'Office', 'type' => 'application/msword',       'show' => 'download', 'check' => 'cfb:word'],
		'xls'  => ['group' => 'Office', 'type' => 'application/vnd.ms-excel', 'show' => 'download', 'check' => 'cfb:excel'],
		'rtf'  => ['group' => 'Office', 'type' => 'application/rtf',          'show' => 'download', 'check' => 'rtf'],

		// OpenDocument (LibreOffice)
		'odt'  => ['group' => 'OpenDocument', 'type' => 'application/vnd.oasis.opendocument.text',         'show' => 'download', 'check' => 'odf:text'],
		'ods'  => ['group' => 'OpenDocument', 'type' => 'application/vnd.oasis.opendocument.spreadsheet',  'show' => 'download', 'check' => 'odf:spreadsheet'],
		'odp'  => ['group' => 'OpenDocument', 'type' => 'application/vnd.oasis.opendocument.presentation', 'show' => 'download', 'check' => 'odf:presentation'],

		// Apple (iWork 2013 and later: ZIP inside)
		'pages'   => ['group' => 'Apple', 'type' => 'application/vnd.apple.pages',   'show' => 'download', 'check' => 'iwork'],
		'numbers' => ['group' => 'Apple', 'type' => 'application/vnd.apple.numbers', 'show' => 'download', 'check' => 'iwork'],
		'key'     => ['group' => 'Apple', 'type' => 'application/vnd.apple.keynote', 'show' => 'download', 'check' => 'iwork'],

		// Books
		'epub' => ['group' => 'Books', 'type' => 'application/epub+zip', 'show' => 'download', 'check' => 'epub'],

		// Music
		'mid'      => ['group' => 'Music', 'type' => 'audio/midi',                             'show' => 'download', 'check' => 'finfo:audio/midi,audio/x-midi'],
		'midi'     => ['group' => 'Music', 'type' => 'audio/midi',                             'show' => 'download', 'check' => 'finfo:audio/midi,audio/x-midi'],
		'musicxml' => ['group' => 'Music', 'type' => 'application/vnd.recordare.musicxml+xml', 'show' => 'download', 'check' => 'text'],
		'mxl'      => ['group' => 'Music', 'type' => 'application/vnd.recordare.musicxml',     'show' => 'download', 'check' => 'zipentry:META-INF/container.xml'],
		'mscz'     => ['group' => 'Music', 'type' => 'application/x-musescore',                'show' => 'download', 'check' => 'zipentry:*.mscx'],

		// Learning tools
		'sb3' => ['group' => 'Learning tools', 'type' => 'application/x.scratch.sb3',     'show' => 'download', 'check' => 'zipentry:project.json'],
		'ggb' => ['group' => 'Learning tools', 'type' => 'application/vnd.geogebra.file', 'show' => 'download', 'check' => 'zipentry:geogebra.xml'],

		// Calendar
		'ics' => ['group' => 'Calendar', 'type' => 'text/calendar', 'show' => 'download', 'check' => 'ics'],

		// Bundles (F3: holds only what could be uploaded on its own; P-8 B)
		'zip' => ['group' => 'Bundles', 'type' => 'application/zip', 'show' => 'download', 'check' => 'zip'],
		],

	'warning' => [
		'programs' => [
			'label'   => 'Programs and installers',
			'endings' => ['exe', 'msi', 'com', 'scr', 'pif', 'bat', 'cmd', 'ps1', 'vbs', 'js', 'jse', 'wsf', 'hta', 'sh', 'jar', 'apk', 'app'],
			'reason'  => 'A program runs with the full rights of whoever opens it. It can read, change or delete anything that person can, and install anything.',
			],
		'disk-images' => [
			'label'   => 'Disk images',
			'endings' => ['iso', 'img', 'vhd', 'vhdx', 'dmg'],
			'reason'  => 'A disk image opens with one click, and programs inside it skip the warning Windows shows for downloaded files.', // word: computer files
			],
		'help-registry' => [
			'label'   => 'Help and registry files', // word: computer files
			'endings' => ['chm', 'reg'],
			'reason'  => 'A compiled help file can run programs when opened; a registry file changes Windows settings when opened.', // word: computer files
			],
		'web-script' => [
			'label'   => 'Web pages and pictures with script',
			'endings' => ['html', 'htm', 'svg', 'xml'],
			'reason'  => 'These can run script when opened from a computer, with access to that computer\'s files.', // word: computer files
			],
		'postscript' => [
			'label'   => 'PostScript',
			'endings' => ['eps', 'ps'],
			'reason'  => 'PostScript is a programming language. Programs that show it have been broken into through it.',
			],
		'office-macros' => [
			'label'   => 'Office files with macros', // word: computer files
			'case'    => 'office-macros',
			'endings' => ['docm', 'xlsm', 'pptm'],
			'reason'  => 'Macros are the usual way Office files infect a computer. With this added, Word, Excel, PowerPoint and LibreOffice files carrying macros are accepted, and so are Word files from before 1997, which cannot be checked for them.', // word: computer files
			],
		'old-powerpoint' => [
			'label'   => 'Old PowerPoint',
			'endings' => ['ppt'],
			'reason'  => 'Old PowerPoint files are not checked for macros. Saving as .pptx avoids this.', // word: computer files
			],
		'office-objects' => [
			'label'   => 'Office files with dangerous embedded objects', // word: computer files
			'case'    => 'office-objects',
			'endings' => [],
			'reason'  => 'A file wrapped inside a document can be a program that runs when double-clicked, and old equation objects are the route of a widely used attack on Word. With this added, Word, Excel, PowerPoint, LibreOffice and RTF files carrying either are accepted.', // word: computer files
			],
		],

	'refuse' => [
		'endings' => [
			// Run by a web server
			'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'phpt',
			'shtml', 'cgi', 'pl', 'py', 'asp', 'aspx', 'ashx', 'asmx', 'cer', 'jsp', 'jspx',
			// Act on a Windows computer without being opened (sign-ins leak
			// when the folder is merely shown)
			'lnk', 'url', 'scf', 'library-ms', 'searchconnector-ms',
			],
		// Whole names, any letter case
		'names' => ['.htaccess', '.htpasswd', '.user.ini', 'web.config', 'desktop.ini'],
		],
	];
