<?php

/**
 * Writes "Made with AI" under the pictures whose file says so.
 *
 * Bludit makes an object of every class that is there once this file is loaded. The two classes that read
 * pictures are therefore loaded later, in read().
 */
class pluginAiPictureLabel extends Plugin
{
	/** @var ?dbJSON What the pictures say: path below bl-content/uploads => array(time and size, status, source) */
	private $seen = null;

	private $changed = false;

	/** The settings page looks at new pictures for this many seconds and goes on the next time it is opened. */
	const SECONDS = 10;

	/** The settings page lists no more pictures than this. */
	const ROWS = 200;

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

	public function siteHead()
	{
		return '<style>.ai-picture-label{display:block;margin:.35em 0 1em;font-size:.8em;line-height:1.4}</style>' . PHP_EOL;
	}

	public function beforeSiteLoad()
	{
		global $content, $page;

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
	}

	/** The cover stands in the theme, out of reach. Its label comes first on the page. */
	public function pageBegin()
	{
		global $L, $page;

		$cover = $this->getValue('cover') && is_object($page) ? $page->coverImage() : false;
		$label = $cover ? $this->label($cover, $L->get('ai-picture-label-cover') . ' ') : '';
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
				. '<textarea id="js' . $field . '" name="' . $field . '" rows="4" dir="auto">' . $this->getValue($field) . '</textarea>'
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

		$end = microtime(true) + self::SECONDS;
		$paths = $this->pictures();
		$rows = '';
		$count = $looked = 0;
		foreach ($paths as $path) {
			if (microtime(true) > $end) {
				break;
			}
			$looked++;
			$picture = $this->look($path);
			if ($picture === null || $picture[1] === '') {
				continue;
			}
			if (++$count <= self::ROWS) {
				$rows .= '<tr><td>' . Sanitize::html($path) . '</td><td>' . $this->text($picture[1]) . '</td><td>'
					. Sanitize::html($picture[2]) . '</td></tr>';
			}
		}
		if ($looked === count($paths)) {
			// Pictures that are gone are forgotten here.
			$kept = array_intersect_key($this->seen()->db, array_flip($paths));
			$this->changed = $this->changed || count($kept) !== count($this->seen()->db);
			$this->seen()->db = $kept;
		}
		$this->remember();

		$words = str_replace(array('{looked}', '{all}', '{found}'), array($looked, count($paths), $count), $this->text('looked'));
		$html = '<h6 class="mt-4 mb-2 pb-2 border-bottom text-uppercase">' . $this->text('found') . '</h6><p>' . $words . '</p>';

		return $rows === '' ? $html : $html . '<table class="table table-sm"><tbody>' . $rows . '</tbody></table>';
	}

	/** Paths below bl-content/uploads, without thumbnails and without the pictures of users. */
	private function pictures()
	{
		$paths = array();
		$folders = array('');
		while ($folders) {
			$folder = array_pop($folders);
			foreach (@scandir(PATH_UPLOADS . $folder) ?: array() as $name) {
				$path = $folder . $name;
				if ($name[0] === '.' || $name === 'thumbnails' || $path === 'profiles') {
					continue;
				}
				if (is_dir(PATH_UPLOADS . $path)) {
					$folders[] = $path . '/';
				} elseif (preg_match('/\.(jpe?g|png|webp|avif)$/i', $name)) {
					$paths[] = $path;
				}
			}
		}
		sort($paths);

		return $paths;
	}

	/** Puts a label behind every picture that needs one. Scripts, comments and the like stay as they are. */
	private function withLabels($html)
	{
		if (!is_string($html) || stripos($html, '<img') === false) {
			return $html;
		}

		$image = '<img\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>';
		$labelled = preg_replace_callback(
			'~(?:<(script|style|textarea|template|noscript)\b.*?</\1\s*>|<!--.*?-->)(*SKIP)(*FAIL)|<picture\b.*?</picture\s*>|' . $image . '~is',
			function ($found) use ($image) {
				if (!preg_match('~' . $image . '~is', $found[0], $tag)) {
					return $found[0];
				}
				// Plugins that load pictures late keep the address in data-src.
				preg_match_all('~\s(?:data-)?src\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $tag[0], $addresses, PREG_SET_ORDER);
				foreach ($addresses as $address) {
					$label = $this->label(html_entity_decode(end($address), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
					if ($label !== '') {
						return $found[0] . $label;
					}
				}

				return $found[0];
			},
			$html
		);

		return $labelled === null ? $html : $labelled;
	}

	private function label($address, $before = '')
	{
		list($status, $source) = $this->status(trim($address));
		if ($status === '' || ($status === 'altered' && $this->getValue('onlyGenerated'))) {
			return '';
		}
		$own = trim($this->getValue($status));

		// Bludit has escaped what stands in the settings.
		return '<span class="ai-picture-label" title="' . Sanitize::html($source) . '">' . Sanitize::html($before)
			. ($own === '' ? $this->text($status) : $own) . '</span>';
	}

	/** Status and source of a picture. The two lists in the settings come first, then what the file says. */
	private function status($address)
	{
		if (stripos($address, 'data:') === 0) {
			return array('', '');
		}
		$path = $this->path($address);
		$names = array_filter(array($address, $path, basename($path)));
		if (array_intersect($names, $this->names('never'))) {
			return array('', '');
		}
		$picture = $path === '' ? null : $this->look($path);
		if ($picture !== null && $picture[1] !== '') {
			return array($picture[1], $picture[2]);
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

		return strpos($path, '..') !== false || strpbrk($path, "\\\0") !== false ? '' : preg_replace('~(^|/)thumbnails/~', '$1', $path);
	}

	/** What a picture says, from the notes of this plugin when it has not changed since. */
	private function look($path)
	{
		$file = PATH_UPLOADS . $path;
		if (!is_file($file)) {
			return null;
		}
		$stamp = filemtime($file) . ' ' . filesize($file);
		$known = isset($this->seen()->db[$path]) ? $this->seen()->db[$path] : null;
		if (is_array($known) && count($known) === 3 && $known[0] === $stamp) {
			return $known;
		}
		if (!$this->canRead()) {
			return array($stamp, '', '');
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

	private function remember()
	{
		if ($this->changed && is_dir($this->workspace())) {
			$this->seen()->save();
		}
		$this->changed = false;
	}

	private function text($key)
	{
		global $L;

		return Sanitize::html($L->get('ai-picture-label-' . $key));
	}
}
