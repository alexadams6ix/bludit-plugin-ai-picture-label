<?php

declare(strict_types=1);

/**
 * Installs a real Bludit, switches the plugin on in the admin panel, and looks at the pages a visitor gets.
 * Run: php tests/in-bludit.php <an empty copy of Bludit> [port]
 * SERVER_PHP=php8.0 runs the site with another PHP than this script.
 */

require __DIR__ . '/pictures.php';

[$bludit, $port] = [rtrim($argv[1], '/'), $argv[2] ?? '8123'];
$site = "http://127.0.0.1:$port";
$jar = tempnam(sys_get_temp_dir(), 'jar');
$log = "$bludit/../server.log";
$failed = 0;

function check(string $what, bool $right, string $more = ''): void
{
    global $failed;
    echo $right ? 'ok   ' : 'FAIL ', $what, $right ? '' : "\n     $more", "\n";
    $failed += $right ? 0 : 1;
}

function ask(string $address, ?array $form = null): string
{
    global $site, $jar;
    $request = curl_init($site . $address);
    curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Accept-Language: en-US,en']]);
    if ($form !== null) {
        curl_setopt($request, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $answer = curl_exec($request);
    unset($request);

    return is_string($answer) ? $answer : '';
}

function token(string $page): string
{
    return preg_match('/name="tokenCSRF"[^>]*value="([^"]+)"/', $page, $found) ? $found[1] : '';
}

/** The lines this plugin has written, as text. */
function lines(string $page): array
{
    preg_match_all('~<span class="ai-picture-label" title="([^"]*)">([^<]*)</span>~', $page, $found, PREG_SET_ORDER);

    return array_map(fn ($line) => $line[2] . ($line[1] === '' ? '' : " [$line[1]]"), $found);
}

/** Puts this text into the page and returns the page as a visitor gets it. */
function write(string $text): string
{
    global $bludit, $key;
    file_put_contents("$bludit/bl-content/pages/$key/index.txt", $text);

    return ask("/$key");
}

passthru('cp -R ' . escapeshellarg(dirname(__DIR__) . '/ai-picture-label') . ' ' . escapeshellarg("$bludit/bl-plugins/"));
// Bludit silences everything but fatal errors. Here every notice counts.
$init = "$bludit/bl-kernel/boot/init.php";
file_put_contents($init, str_replace('error_reporting(E_ERROR);', 'error_reporting(E_ALL);', file_get_contents($init), $silenced));
check('every notice of the site is written down', $silenced === 1);
$server = proc_open([getenv('SERVER_PHP') ?: 'php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=-1', '-S', "127.0.0.1:$port", '-t', $bludit], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $bludit);
register_shutdown_function(fn () => proc_terminate($server));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', (int) $port); $i++) {
    usleep(100000);
}

ask('/install.php', ['password' => 'only-for-this-test', 'timezone' => 'UTC']);
$key = 'follow-bludit';
$pages = array_map('basename', glob("$bludit/bl-content/pages/*", GLOB_ONLYDIR));
$key = in_array($key, $pages, true) ? $key : $pages[0];

$uploads = "$bludit/bl-content/uploads";
$note = xmp('Iptc4xmpExt:DigitalSourceType="' . SOURCE . 'trainedAlgorithmicMedia"');
$adobe = "http://ns.adobe.com/xap/1.0/\0";
$files = [
    'made.jpg' => jpegWithCredentials(credentials('trainedAlgorithmicMedia'), 60000),
    'changed.png' => png(chunk('caBX', credentials('digitalCapture', 'trainedAlgorithmicMedia'))),
    'two words.jpg' => jpeg(segment(0xE1, $adobe . $note)),
    'photo.jpg' => jpeg(),
    'broken.jpg' => "\xFF\xD8\xFF\xE1\xFF\xFFhttp",
    'secret.jpg' => jpegWithCredentials(credentials('trainedAlgorithmicMedia'), 60000),
];
foreach ($files as $name => $bytes) {
    file_put_contents("$uploads/$name", $bytes);
}
// Bludit keeps the pictures of a page in one folder and links it a second time under the name of the page.
@mkdir("$uploads/pages/0123456789abcdef", 0755, true);
symlink("$uploads/pages/0123456789abcdef", "$uploads/pages/a-page");
symlink($uploads, "$uploads/round-and-round");
copy("$uploads/made.jpg", "$uploads/pages/0123456789abcdef/own.jpg");
file_put_contents("$uploads/thumbnails/made.jpg", jpeg());
file_put_contents("$bludit/bl-content/outside.jpg", $files['made.jpg']);

$up = '/bl-content/uploads';
$text = "<p>Before</p><p><img src=\"$site$up/made.jpg\" alt=\"A fox > a hare\"></p>";
$page = write($text);
check('nothing changes before the plugin is on', str_contains($page, 'made.jpg') && lines($page) === []);
if (!str_contains($page, 'made.jpg')) {
    echo "The site does not answer.\n", substr(strip_tags($page), 0, 400), "\n";
    exit(1);
}

$page = ask('/admin/');
ask('/admin/', ['tokenCSRF' => token($page), 'username' => 'admin', 'password' => 'only-for-this-test', 'save' => '']);
$settings = ask('/admin/install-plugin/pluginAiPictureLabel');
check('the settings page opens', str_contains($settings, 'name="onlyGenerated"'), substr(strip_tags($settings), 0, 400));
if (getenv('SERVER_PHP')) {
    check('an old PHP is told so', str_contains($settings, 'needs PHP 8.1 or newer'));
    ask('/admin/configure-plugin/pluginAiPictureLabel', ['tokenCSRF' => token($settings), 'save' => '', 'more' => 'photo.jpg']);
    $page = write("<img src=\"$up/made.jpg\"><img src=\"$up/photo.jpg\">");
    check('there only the named pictures get a line', lines($page) === ['Made with AI'], implode(', ', lines($page)));
    finish();
}
check('it lists the marked pictures, each one once', str_contains($settings, '7 pictures looked at, 5 carry a note.</p>') && substr_count($settings, 'own.jpg') === 1, substr(strip_tags(strstr($settings, 'Pictures with a note') ?: $settings), 0, 600));
check('it does not warn about the version of Bludit', !str_contains($settings, 'may not be supported'));

$page = write($text);
check('a picture made with AI gets its line', lines($page) === ['Made with AI [Content Credentials]'], implode(', ', lines($page)));
check('the line stands right behind the picture', str_contains($page, 'alt="A fox > a hare"><span class="ai-picture-label"'));
check('the style is there', substr_count($page, '<style>.ai-picture-label') === 1);

$page = write("<img src='$up/changed.png'><img src=$up/photo.jpg><img src=\"$up/broken.jpg\"><img alt=\"\" src=\"$up/two%20words.jpg?v=2#x\">");
check('changed, not marked, broken, and a name with a space', lines($page) === ['Changed with AI [Content Credentials]', 'Made with AI [IPTC photo metadata]'], implode(', ', lines($page)));

$page = write("<img src=\"$up/thumbnails/made.jpg\"><img src=\"$up/pages/0123456789abcdef/own.jpg\"><img src=\"data:image/gif;base64,R0lGOD\" data-src=\"$up/made.jpg\">");
check('thumbnails, pictures of one page, pictures that load late', count(lines($page)) === 3, implode(', ', lines($page)));

$page = write("<picture><source srcset=\"$up/made.webp\"><img src=\"$up/made.jpg\"></picture><a href=\"/\"><img src=\"$up/made.jpg\"></a>");
check('the line stands behind a picture element, not in it', str_contains($page, '</picture><span class="ai-picture-label"') && count(lines($page)) === 2);

check('behind a link too, when there is only the picture in it', str_contains($page, '</a><span class="ai-picture-label"'));

$page = write("<img src=\"$up/photo.jpg\" srcset=\"$up/photo.jpg 400w, $up/made.jpg 800w\"><picture><source srcset='$up/changed.png, $up/photo.jpg 2x'><img src=\"$up/photo.jpg\"></picture>");
check('the other sizes of a picture', lines($page) === ['Made with AI [Content Credentials]', 'Changed with AI [Content Credentials]'], implode(', ', lines($page)));

$inside = "<div data-content=\"<img src='$up/made.jpg'><b>\">A</div><img alt=\"See src='$up/made.jpg'\" src=\"$up/photo.jpg\"><img-compare src=\"$up/made.jpg\"></img-compare>";
$page = write($inside);
check('the insides of other tags stay as they are', str_contains($page, $inside), implode(', ', lines($page)));

$page = write("<picture><img src=\"$up/made.jpg\"><p><img src=\"$up/changed.png\"></p><picture><img src=\"$up/photo.jpg\"></picture>");
check('a picture element that is never closed', count(lines($page)) === 2 && strpos($page, 'made.jpg"><span') !== false, implode(', ', lines($page)));

$long = str_repeat('if (a < b) { c(-1); } ', 60000);
$page = write("<script>$long</script><!-- $long --><p title=\"$long\"><img src=\"$up/made.jpg\"></p><picture>$long");
check('a page of 5 MB', count(lines($page)) === 1, strlen($page) . ' bytes, ' . implode(', ', lines($page)));

copy("$uploads/made.jpg", "$uploads/fox..jpg");
file_put_contents("$uploads/old.png", $files['changed.png']);
$page = write("<img src=\"$up/fox..jpg\"><img src=\"$up/thumbnails/old.jpg\">");
check('two dots in a name, and a thumbnail of an older Bludit', count(lines($page)) === 2, implode(', ', lines($page)));
unlink("$uploads/fox..jpg");
unlink("$uploads/old.png");

$page = write("<script>var a = '<img src=\"$up/made.jpg\">';</script><!-- <img src=\"$up/made.jpg\"> --><textarea><img src=\"$up/made.jpg\"></textarea>");
check('scripts, comments and text fields stay as they are', lines($page) === [], implode(', ', lines($page)));

$page = write("<img src=\"$up/../outside.jpg\"><img src=\"$up/%2e%2e/outside.jpg\"><img src=\"https://example.com$up/made.jpg\"><img src=\"$up/not-there.jpg\"><img src=\"$up/\"><img src=\"$up\"><img>");
check('nothing outside the uploads is read', lines($page) === [], implode(', ', lines($page)));

$page = write("![A fox]($up/made.jpg)\n\nFirst\n\n<!-- pagebreak -->\n\nSecond ![A hare]($up/changed.png)");
check('Markdown', count(lines($page)) === 2 && str_contains($page, 'Second'), implode(', ', lines($page)));
$home = ask('/');
check('the start page shows the part before the break', lines($home) === ['Made with AI [Content Credentials]'], implode(', ', lines($home)));

// The same name, another picture.
write("<img src=\"$up/made.jpg\">");
file_put_contents("$uploads/made.jpg", jpeg(segment(0xFE, 'another picture')));
check('a replaced picture is read again', lines(ask("/$key")) === []);
file_put_contents("$uploads/made.jpg", $files['made.jpg'] . 'x');
check('and again', count(lines(ask("/$key"))) === 1);
$seen = "$bludit/bl-content/workspaces/ai-picture-label/pictures.php";
check('what was read is kept', str_contains((string) @file_get_contents($seen), 'Content Credentials'));
$before = filemtime($seen);
touch($seen, $before - 100);
clearstatcache();
ask("/$key");
clearstatcache();
check('a second visit writes nothing', filemtime($seen) === $before - 100);
file_put_contents($seen, '{"broken');
check('a damaged file of notes does no harm', count(lines(ask("/$key"))) === 1);
check('and is written again', str_contains((string) file_get_contents($seen), 'Content Credentials'));
array_map('unlink', glob(dirname($seen) . '/*'));
rmdir(dirname($seen));
check('a folder that is gone comes back', count(lines(ask("/$key"))) === 1 && is_file($seen) && count(glob(dirname($seen) . '/*')) === 1);

// Two plugins of Bludit that change the page after this one was asked first.
write("<p>A hedgehog</p><p><img src=\"$up/made.jpg\"></p>");
ask('/admin/install-plugin/pluginCustomFieldsParser');
check('together with Custom fields parser', count(lines(ask("/$key"))) === 1);
ask('/admin/uninstall-plugin/pluginCustomFieldsParser');
ask('/admin/install-plugin/pluginSearch');
$found = ask('/search/hedgehog');
check('in the results of Search', !str_contains($found, 'made.jpg') || count(lines($found)) === substr_count($found, 'made.jpg'), implode(', ', lines($found)));
echo '     Search shows ', substr_count($found, 'made.jpg'), " pictures here\n";
ask('/admin/uninstall-plugin/pluginSearch');

$set = function (array $fields) {
    $page = ask('/admin/configure-plugin/pluginAiPictureLabel');

    return ask('/admin/configure-plugin/pluginAiPictureLabel', $fields + ['tokenCSRF' => token($page), 'save' => '']);
};
$settings = $set(['generated' => 'Fox & "AI" <b>', 'altered' => '', 'onlyGenerated' => 'true', 'cover' => 'true', 'more' => "photo.jpg\r\nhttps://example.com/far.png?a=1&b=2\r\n", 'never' => 'secret.jpg']);
check('the settings come back', str_contains($settings, 'Fox &amp; &quot;AI&quot; &lt;b&gt;') && str_contains($settings, "far.png?a=1&amp;b=2"));
$page = write("<img src=\"$up/made.jpg\"><img src=\"$up/changed.png\"><img src=\"$up/photo.jpg\"><img src=\"https://example.com/far.png?a=1&amp;b=2\"><img src=\"$up/secret.jpg\">");
check('own words, the two lists, no line for changed pictures', lines($page) === array_merge(['Fox &amp; &quot;AI&quot; &lt;b&gt; [Content Credentials]'], array_fill(0, 2, 'Fox &amp; &quot;AI&quot; &lt;b&gt;')), implode(', ', lines($page)));

$set(['generated' => '', 'altered' => '', 'onlyGenerated' => 'false', 'cover' => 'true', 'more' => '', 'never' => '']);
$database = "$bludit/bl-content/databases/pages.php";
$stored = file_get_contents($database);
[$first, $json] = explode("\n", $stored, 2);
$list = json_decode($json, true);
$list[$key]['coverImage'] = 'cover.jpg';
// Bludit keeps the pictures of a page in a folder of their own.
$own = "$uploads/pages/{$list[$key]['uuid']}";
@mkdir($own, 0755, true);
copy("$uploads/made.jpg", "$own/cover.jpg");
file_put_contents($database, $first . "\n" . json_encode($list));
$page = write('<p>Only words</p>');
check('the cover has its line at the top', lines($page) === ['Cover picture: Made with AI [Content Credentials]'], implode(', ', lines($page)));
check('but not in a list of pages', !str_contains(ask('/'), 'Cover picture:'));
$set(['cover' => 'false']);
check('the cover line can be switched off', lines(ask("/$key")) === []);

// A picture that is gone is forgotten, and the plugin goes without a trace.
unlink("$uploads/changed.png");
ask('/admin/configure-plugin/pluginAiPictureLabel');
check('a picture that is gone is forgotten', !str_contains((string) file_get_contents($seen), 'changed.png'));
if (getenv('SHOW')) {
    // For the pictures of this plugin: leaves a page and the settings open for a minute.
    array_map('unlink', array_merge(glob("$uploads/*.jpg"), glob("$own/*.jpg")));
    copy(__DIR__ . '/pictures/room.jpg', "$uploads/room.jpg");
    copy(__DIR__ . '/pictures/plain.png', "$uploads/copy.png");
    $list[$key]['title'] = 'A room for the shop window';
    $list[$key]['coverImage'] = '';
    file_put_contents($database, $first . "\n" . json_encode($list));
    write("<p>This one came out of an image model:</p><p><img style=\"width:240px\" src=\"$up/room.jpg\" alt=\"\"></p><p>The same picture after a program dropped the note:</p><p><img style=\"width:130px\" src=\"$up/copy.png\" alt=\"\"></p>");
    file_put_contents("$bludit/settings.html", str_replace('<head>', "<head><base href=\"$site/admin/\">", ask('/admin/configure-plugin/pluginAiPictureLabel')));
    file_put_contents("$bludit/../ready", $key);
    sleep(60);
}
ask('/admin/uninstall-plugin/pluginAiPictureLabel');
check('after it is switched off nothing is left', !is_dir("$bludit/bl-content/workspaces/ai-picture-label") && lines(write("<img src=\"$up/made.jpg\">")) === []);

foreach (glob("$bludit/bl-languages/*.json") as $file) {
    $language = basename($file, '.json');
    $ours = dirname(__DIR__) . '/ai-picture-label/languages/';
    if (glob($ours . substr($language, 0, 2) . '*.json')) {
        check("every kind of the language: $language", is_file("$ours$language.json"));
    }
}
finish();

function finish(): never
{
    global $log, $failed;
    $errors = preg_grep('/PHP (Warning|Fatal|Parse|Deprecated|Notice|Recoverable)|AI Picture Label/', file($log));
    check('no error in the log of the server', !preg_grep('/ai-picture-label|AI Picture Label|pluginAiPictureLabel/i', $errors), implode('', array_slice($errors, 0, 8)));

    echo $failed ? "$failed failed\n" : "all right\n";
    exit($failed ? 1 : 0);
}
