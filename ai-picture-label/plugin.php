<?php

/**
 * Writes "Made with AI" under the pictures whose file says so.
 *
 * Bludit makes an object of every class that is there once this file is loaded. The two classes that read
 * pictures are therefore loaded later, in read().
 */
class pluginAiPictureLabel extends Plugin
{
	/** @var ?dbJSON What the pictures say: path below bl-content/uploads => array(reader, time and size; status; source) */
	private $seen = null;

	private $changed = false;

	/** @var float From this moment on no new picture is read. */
	private $end = 0;

	/** Goes up when the reader learns something new. Then every picture is read again. */
	const READER = 1;

	/** A visitor waits no longer than this many seconds for new pictures. The next visit goes on. */
	const VISIT = 2;

	/** The settings page looks at new pictures for this many seconds and goes on the next time it is opened. */
	const SECONDS = 5;

	/** The settings page lists no more pictures than this. */
	const ROWS = 200;

	/** The inside of a tag. A ">" in quotes does not end it. */
	const INSIDE = '(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>';

	public function init()
	{
		$this->dbFields = array(
			'generated' => '',
			'altered' => '',
			'onlyGenerated' => false,
			'cover' => true,
			'more' => '',
			'never' => ''
		);
	}

	/** The head of the page comes after beforeSiteLoad, where other plugins still change what a page shows. */
	public function siteHead()
	{
		global $content, $page;

		$this->end = microtime(true) + self::VISIT;
		$done = array();
		foreach (array_merge(is_array($content) ? $content : array(), array($page)) as $each) {
			if (!is_object($each) || in_array($each, $done, true)) {
				continue;
			}
			$done[] = $each;
			$html = $each->content();
			$labelled = $this->withLabels($html);
			if ($labelled !== $html) {
				$each->setField('content', $labelled);
			}
		}
		$this->remember();

		return '<style>.ai-picture-label{display:block;margin:.35em 0 1em;font-size:.8em;line-height:1.4}</style>' . PHP_EOL;
	}

	/** The cover stands in the theme, out of reach. Its label comes first on the page. Lists of pages show no label for it. */
	public function pageBegin()
	{
		global $L, $page, $WHERE_AM_I;

		if ($WHERE_AM_I !== 'page' || !is_object($page) || !$this->getValue('cover') || !$page->coverImage()) {
			return '';
		}
		$label = $this->line(array($this->plain($page->coverImage())), $L->get('ai-picture-label-cover') . ' ');
		$this->remember();

		return $label;
	}

	public function form()
	{
		global $L;

		$html = '<div class="alert alert-primary" role="alert">' . $this->description() . '</div>';
		if (!$this->canRead()) {
			$html .= '<div class="alert alert-warning" role="alert">' . $this->text('needs') . '</div>';
		}
		foreach (array('generated', 'altered') as $status) {
			$html .= '<div><label for="js' . $status . '">' . $this->text('words-' . $status) . '</label>'
				. '<input id="js' . $status . '" name="' . $status . '" type="text" dir="auto" value="' . $this->getValue($status) . '"'
				. ' placeholder="' . $this->text($status) . '"></div>';
		}
		foreach (array('onlyGenerated' => 'only-generated', 'cover' => 'show-cover') as $field => $text) {
			$html .= '<div><label for="js' . $field . '">' . $this->text($text) . '</label><select id="js' . $field . '" name="' . $field . '">';
			foreach (array('true' => 'Enabled', 'false' => 'Disabled') as $value => $word) {
				$chosen = $this->getValue($field) === ($value === 'true') ? ' selected' : '';
				$html .= '<option value="' . $value . '"' . $chosen . '>' . $L->get($word) . '</option>';
			}
			$html .= '</select></div>';
		}
		foreach (array('more', 'never') as $field) {
			$html .= '<div><label for="js' . $field . '">' . $this->text($field) . '</label>'
				. '<textarea id="js' . $field . '" name="' . $field . '" rows="4" dir="ltr">' . $this->getValue($field) . '</textarea>'
				. '<span class="tip">' . $this->text($field . '-tip') . '</span></div>';
		}

		return $html . $this->found();
	}

	/** The pictures of this site that carry a mark. */
	private function found()
	{
		if (!$this->canRead()) {
			return '';
		}

		$this->end = microtime(true) + self::SECONDS;
		$rows = '';
		$looked = array();
		$count = 0;
		$all = true;
		foreach ($this->pictures() as $path) {
			if (microtime(true) > $this->end) {
				$all = false;
				break;
			}
			$looked[$path] = true;
			$picture = $this->look($path);
			if ($picture === null || $picture[1] === '') {
				continue;
			}
			if (++$count <= self::ROWS) {
				$rows .= '<tr><td dir="ltr">' . Sanitize::html($path) . '</td><td>' . $this->text($picture[1]) . '</td><td>'
					. Sanitize::html($picture[2]) . '</td></tr>';
			}
		}
		if ($all) {
			// Pictures that are gone are forgotten here.
			$kept = array_intersect_key($this->seen()->db, $looked);
			$this->changed = $this->changed || count($kept) !== count($this->seen()->db);
			$this->seen()->db = $kept;
		}
		$this->remember();

		$words = $this->text('looked') . ($all ? '' : ' ' . $this->text('rest')) . ($count > self::ROWS ? ' ' . $this->text('rows') : '');
		$words = str_replace(array('{looked}', '{found}', '{rows}'), array(count($looked), $count, self::ROWS), $words);
		$html = '<h6 class="mt-4 mb-2 pb-2 border-bottom text-uppercase">' . $this->text('found') . '</h6><p>' . $words . '</p>';

		return $rows === '' ? $html : $html . '<table class="table table-sm"><tbody>' . $rows . '</tbody></table>';
	}

	/**
	 * Paths below bl-content/uploads, without thumbnails and without the pictures of users. Bludit links every folder
	 * of a page a second time under the name of the page, so links are left out.
	 */
	private function pictures()
	{
		$folders = array('');
		while ($folders) {
			$folder = array_pop($folders);
			foreach (@scandir(PATH_UPLOADS . $folder) ?: array() as $name) {
				$path = $folder . $name;
				if ($name[0] === '.' || $name === 'thumbnails' || $path === 'profiles' || is_link(PATH_UPLOADS . $path)) {
					continue;
				}
				if (is_dir(PATH_UPLOADS . $path)) {
					$folders[] = $path . '/';
				} elseif (preg_match('/\.(jpe?g|png|webp|avif)$/i', $name)) {
					yield $path;
				}
			}
		}
	}

	/**
	 * Puts a label behind every picture that needs one: behind the link when the picture is all there is in it, and
	 * behind a picture element. Scripts, comments and the insides of other tags stay as they are.
	 */
	private function withLabels($html)
	{
		if (!is_string($html) || stripos($html, '<img') === false) {
			return $html;
		}

		$closed = '<(script|style|textarea|template|noscript)(?=[\s/>])(?:[^<]++|<(?!/\1[\s/>]))*+|<!--(?:[^-]++|-(?!->))*+';
		$picture = '(?:<picture(?=[\s>])(?:[^<]++|<(?!/?picture[\s>]))*+</picture\s*+>|<img' . self::INSIDE . ')';
		$labelled = preg_replace_callback(
			'~(?:' . $closed . ')(*SKIP)(*FAIL)|<a' . self::INSIDE . '\s*+' . $picture . '\s*+</a\s*+>|' . $picture
				. '|<[a-z][^\s/>]*+' . self::INSIDE . '(*SKIP)(*FAIL)~i',
			function ($found) {
				return $found[0] . $this->line($this->addresses($found[0]));
			},
			$html
		);

		return $labelled === null ? $html : $labelled;
	}

	/** Every address a picture can have. Plugins that load pictures late keep it in data-src. */
	private function addresses($html)
	{
		$addresses = array();
		preg_match_all('~<(?:img|source)' . self::INSIDE . '~i', $html, $tags);
		foreach ($tags[0] as $tag) {
			preg_match_all('~(?<=[\s"\'/])([^\s"\'>/=]++)\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'>]++))~', $tag, $fields, PREG_SET_ORDER);
			foreach ($fields as $field) {
				$value = trim($this->plain(end($field)));
				if (preg_match('/^(data-)?src$/i', $field[1])) {
					$addresses[] = $value;
				} elseif (preg_match('/^(data-)?srcset$/i', $field[1])) {
					foreach (preg_split('/\s+/', $value) as $part) {
						$addresses[] = rtrim($part, ',');
					}
				}
			}
		}

		return $addresses;
	}

	private function plain($text)
	{
		return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function line($addresses, $before = '')
	{
		list($status, $source) = $this->status($addresses);
		if ($status === '' || ($status === 'altered' && $this->getValue('onlyGenerated'))) {
			return '';
		}
		$own = trim($this->getValue($status));

		// Bludit has escaped what stands in the settings.
		return '<span class="ai-picture-label" title="' . Sanitize::html($source) . '">' . Sanitize::html($before)
			. ($own === '' ? $this->text($status) : $own) . '</span>';
	}

	/** Status and source of a picture. The two lists in the settings come first, then what the file says. */
	private function status($addresses)
	{
		$names = $paths = array();
		foreach ($addresses as $address) {
			if ($address === '' || stripos($address, 'data:') === 0) {
				continue;
			}
			$path = $this->path($address);
			$names[] = $address;
			if ($path !== '') {
				$paths[] = $names[] = $path;
				$names[] = substr(strrchr('/' . $path, '/'), 1);
			}
		}
		if (array_intersect($names, $this->names('never'))) {
			return array('', '');
		}
		foreach (array_unique($paths) as $path) {
			$picture = $this->look($path);
			if ($picture !== null && $picture[1] !== '') {
				return array($picture[1], $picture[2]);
			}
		}

		return array(array_intersect($names, $this->names('more')) ? 'generated' : '', '');
	}

	private function names($field)
	{
		return array_filter(array_map('trim', preg_split('/\R/', $this->getValue($field, false))), 'strlen');
	}

	/** The path below bl-content/uploads of a picture of this site, or nothing. A thumbnail stands for its picture. */
	private function path($address)
	{
		$parts = parse_url($address);
		$host = function ($name) {
			return preg_replace('/^www\./', '', strtolower((string) $name));
		};
		if (!is_array($parts) || !isset($parts['path']) || strpos($parts['path'], HTML_PATH_UPLOADS) !== 0
			|| (isset($parts['host']) && $host($parts['host']) !== $host(parse_url(DOMAIN, PHP_URL_HOST)))) {
			return '';
		}
		$path = rawurldecode(substr($parts['path'], strlen(HTML_PATH_UPLOADS)));

		if (preg_match('~(^|/)\.\.(/|$)~', $path) || strpbrk($path, "\\\0") !== false) {
			return '';
		}
		$picture = preg_replace('~(^|/)thumbnails/~', '$1', $path);
		if ($picture !== $path && !@is_file(PATH_UPLOADS . $picture)) {
			// Older versions of Bludit saved every thumbnail as .jpg.
			foreach (array('png', 'webp') as $type) {
				$other = preg_replace('/jpg$/', $type, $picture);
				if (@is_file(PATH_UPLOADS . $other)) {
					return $other;
				}
			}
		}

		return $picture;
	}

	/** What a picture says, from the notes of this plugin when it has not changed since. */
	private function look($path)
	{
		$file = PATH_UPLOADS . $path;
		if (!@is_file($file)) {
			return null;
		}
		$stamp = self::READER . ' ' . @filemtime($file) . ' ' . @filesize($file);
		$known = isset($this->seen()->db[$path]) ? $this->seen()->db[$path] : null;
		if (is_array($known) && count($known) === 3 && $known[0] === $stamp) {
			return $known;
		}
		if (!$this->canRead()) {
			return array($stamp, '', '');
		}
		if (microtime(true) > $this->end) {
			return null;
		}
		$this->changed = true;

		return $this->seen()->db[$path] = array_merge(array($stamp), $this->read($file));
	}

	/** A page is never lost because of a picture: whatever goes wrong is written to the error log. */
	private function read($file)
	{
		try {
			require_once __DIR__ . '/classes/PictureNotes.php';
			require_once __DIR__ . '/classes/AiMark.php';
			$mark = \Imagera\AiPictureLabel\AiMark::read($file);

			return $mark ? array($mark->status, $mark->source) : array('', '');
		} catch (\Throwable $error) {
			error_log('AI Picture Label: ' . basename($file) . ': ' . $error->getMessage());

			return array('', '');
		}
	}

	private function canRead()
	{
		return PHP_VERSION_ID >= 80100 && class_exists('DOMDocument');
	}

	private function seen()
	{
		if ($this->seen === null) {
			$this->seen = new dbJSON($this->workspace() . 'pictures.php');
		}

		return $this->seen;
	}

	/** Written beside the old file first, so that a full disk or a second visitor never leaves half a file. */
	private function remember()
	{
		if (!$this->changed) {
			return;
		}
		$this->changed = false;
		$folder = $this->workspace();
		if (!is_dir($folder) && !@mkdir($folder, DIR_PERMISSIONS, true)) {
			return;
		}
		$text = "<?php defined('BLUDIT') or die('Bludit CMS.'); ?>" . PHP_EOL . json_encode($this->seen()->db, JSON_INVALID_UTF8_SUBSTITUTE);
		$draft = $folder . uniqid('', true) . '.php';
		if (@file_put_contents($draft, $text) !== strlen($text) || !@rename($draft, $folder . 'pictures.php')) {
			@unlink($draft);
		}
	}

	private function text($key)
	{
		global $L;

		return Sanitize::html($L->get('ai-picture-label-' . $key));
	}
}
