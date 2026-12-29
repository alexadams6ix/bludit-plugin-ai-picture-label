# AI Picture Label for Bludit

Many programs that make pictures with AI write that into the file. This plugin reads the note and writes a line under the
picture: "Made with AI" or "Changed with AI".

It needs no key and no outside service. Nothing leaves your server, and your pages and pictures stay as they are: the line
is added while a page is shown.

## Install

1. Download `ai-picture-label.zip` from the [newest release](https://github.com/alexadams6ix/bludit-plugin-ai-picture-label/releases/latest) and unpack it.
2. Copy the folder `ai-picture-label` into `bl-plugins`.
3. In the admin panel, open Plugins and activate AI Picture Label.

It works with Bludit 3.19 to 3.22 and needs PHP 8.1 or newer with the DOM extension.

## What it reads

| Note | Who writes it |
|---|---|
| Content Credentials (C2PA) | OpenAI, Google, Seedream, FLUX, Ideogram, Recraft and others |
| IPTC photo metadata, "digital source type" | Meta, imagera.ai and others who follow the photo metadata standard |
| Settings of Stable Diffusion programs, ComfyUI workflows | The programs people run on their own computer |
| The AIGC label of the Chinese standard GB 45438-2025 | Qwen and others in China |

It reads JPEG, PNG, WebP and AVIF files in `bl-content/uploads`. Hold the mouse over a line to see which note it was. A
picture is read once, and again when the file changes. When a page shows many new pictures, the plugin stops reading after two
seconds, so that nobody waits, and goes on with the next visit.

## Settings

- Your own words for the two lines. Without them, the line is in the language of your site: English, German, Spanish, French,
  Italian, Dutch or Portuguese.
- No line under pictures that were only changed with AI, for example a photo with a new background.
- A line for the cover picture, at the top of its page. Lists of pages show no line for covers.
- A list of pictures that were made with AI although the file doesn't say so, also on other websites.
- A list of pictures that never get a line.

Below the settings stands a table of the pictures that carry a note, the first 200 of them. On a large site it takes a few
visits of that page until all pictures have been looked at.

## What it cannot do

- A picture without a note gets no line, and it can still be made with AI. Screenshots carry no note, and many websites and
  messengers remove it.
- The plugin believes the file. It does not check the signature of Content Credentials.
- The line does not appear in the RSS feed, in the API, or in pictures that a theme or a script adds to the page.
- The line for the cover needs a theme that calls `pageBegin`, as the themes that come with Bludit do. Popeye shows no covers:
  switch the line off there.
- Bludit's reading time counts the words of the lines too.
- It does not settle a legal duty. The European Union's rules on deepfakes, for example, apply to the people who make and
  publish them, with or without this line.

## Change the look

The line is `<span class="ai-picture-label">`. Your theme can style that class.

## Develop

`phpunit` runs the tests of the reader. `php tests/in-bludit.php <an empty copy of Bludit>` installs that copy, switches the
plugin on and looks at the pages a visitor gets. GitHub runs both
with Bludit 3.19, 3.20, 3.21 and 3.22 on PHP 8.1 to 8.5.

Made by the [imagera.ai](https://imagera.ai/) team. The same reader exists for
[Kirby](https://github.com/alexadams6ix/kirby-ai-marks), [Grav](https://github.com/alexadams6ix/grav-plugin-ai-mark-reader),
[Omeka S](https://github.com/alexadams6ix/omeka-s-module-DigitalSourceType) and
[NodeBB](https://github.com/alexadams6ix/nodebb-plugin-ai-picture-label). The code was written with AI assistance (Claude Code). MIT licence.
