<?php

namespace Tests\Unit;

use App\Modules\ServiceSlides\Support\OdpDeckBuilder;
use App\Modules\ServiceSlides\Support\OdpInspector;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;
use ZipArchive;

class OdpDeckBuilderTest extends TestCase
{
    public function test_it_merges_template_slides_and_song_decks_and_drops_trailing_blanks(): void
    {
        $destination = storage_path('framework/testing/merged-music.odp');
        $warnings = (new OdpDeckBuilder)->build(
            $this->fixture('music-template.odp'),
            [
                ['type' => 'template_slide', 'index' => 0],
                ['type' => 'template_slide', 'index' => 1],
                ['type' => 'source', 'path' => $this->fixture('kumi-ori.odp')],
                ['type' => 'template_slide', 'index' => 1],
                ['type' => 'source', 'path' => $this->fixture('trees-of-the-field.odp')],
            ],
            $destination,
        );

        $this->assertSame([], $warnings);
        $slides = $this->slideTexts($destination);
        $this->assertCount(14, $slides);
        $this->assertStringContainsString('Welcome', $slides[0]);
        $this->assertStringContainsString('Kumi Ori', implode("\n", $slides));
        $this->assertStringContainsString('Trees of The Field', implode("\n", $slides));
        $this->assertSame(1, $this->uniqueImageCount($destination));
        $this->assertSettingsFollowPages($destination);
        $this->assertIdsAreUnique($destination);
        $this->assertReferencesResolve($destination);
        $this->assertShapesFitSlide($destination, 11.02431 * 2.54, 6.20139 * 2.54);
    }

    public function test_it_slots_liturgy_items_around_a_title_slide(): void
    {
        $destination = storage_path('framework/testing/merged-liturgy.odp');
        $warnings = (new OdpDeckBuilder)->build(
            $this->fixture('liturgy-template.odp'),
            [
                ['type' => 'source', 'path' => $this->fixture('psalm-19.odp')],
                ['type' => 'source', 'path' => $this->fixture('shema.odp')],
                ['type' => 'template_slide', 'index' => 0],
                ['type' => 'source', 'path' => $this->fixture('amidah.odp')],
                ['type' => 'source', 'path' => $this->fixture('adon-olam.odp')],
            ],
            $destination,
        );

        $this->assertSame([], $warnings);
        $slides = $this->slideTexts($destination);
        $this->assertGreaterThanOrEqual(8, count($slides));
        $this->assertStringContainsString('Congregational Prayer', implode("\n", $slides));
        $this->assertStringContainsString('Psalm 19', $slides[0]);
        $this->assertIdsAreUnique($destination);
        $this->assertReferencesResolve($destination);
    }

    public function test_songs_with_identical_masters_but_different_backgrounds_keep_their_own_master(): void
    {
        $white = storage_path('framework/testing/edited-white-kumi-ori.odp');
        copy($this->fixture('kumi-ori.odp'), $white);
        $zip = new ZipArchive;
        $zip->open($white);
        $styles = $zip->getFromName('styles.xml');
        $zip->addFromString('styles.xml', preg_replace(
            '/(<style:style style:name="Mdp1" style:family="drawing-page"><style:drawing-page-properties [^>]*?)draw:fill="bitmap" draw:fill-image-name="background"/',
            '$1draw:fill="solid" draw:fill-color="#ffffff"',
            $styles,
            1,
        ));
        $zip->close();

        $destination = storage_path('framework/testing/merged-music-backgrounds.odp');
        (new OdpDeckBuilder)->build(
            $this->fixture('music-template.odp'),
            [
                ['type' => 'source', 'path' => $this->fixture('kumi-ori.odp')],
                ['type' => 'source', 'path' => $white],
            ],
            $destination,
        );

        [$content] = $this->documents($destination);
        preg_match_all('/<draw:page\b[^>]*draw:master-page-name="([^"]+)"/', $content, $matches);
        $this->assertCount(2, array_unique($matches[1]));
        $this->assertReferencesResolve($destination);
    }

    public function test_the_manifest_declares_the_document_version_and_lists_every_file(): void
    {
        $destination = $this->mergedSongs();
        $zip = new ZipArchive;
        $zip->open($destination);
        $manifest = new DOMDocument;
        $manifest->loadXML($zip->getFromName('META-INF/manifest.xml'));
        $files = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $files[] = $zip->getNameIndex($index);
        }
        $zip->close();

        preg_match('/office:version="([^"]+)"/', $this->documents($destination)[0], $version);
        $this->assertSame($version[1], $manifest->documentElement->getAttribute('manifest:version'));

        $listed = [];
        foreach ($manifest->getElementsByTagName('file-entry') as $entry) {
            $listed[$entry->getAttribute('manifest:full-path')] = $entry->getAttribute('manifest:version');
        }
        $this->assertSame($version[1], $listed['/']);
        $this->assertSame([], array_diff($files, array_keys($listed), ['mimetype', 'META-INF/manifest.xml']));
    }

    public function test_it_drops_masters_and_styles_no_slide_uses(): void
    {
        [$content, $styles] = $this->documents($this->mergedSongs());

        preg_match_all('/<draw:page\b[^>]*draw:master-page-name="([^"]+)"/', $content, $used);
        preg_match_all('/<style:master-page\b[^>]*style:name="([^"]+)"/', $styles, $masters);
        $this->assertEqualsCanonicalizing(array_values(array_unique($used[1])), $masters[1]);

        preg_match_all('/<style:style\b[^>]*style:display-name="([^"]+)"/', $styles, $displayNames);
        $this->assertSame($displayNames[1], array_values(array_unique($displayNames[1])));
        $this->assertStringContainsString('-outline9"', $styles);
    }

    public function test_a_closing_blank_slide_with_speaker_notes_does_not_double_the_separator(): void
    {
        $destination = storage_path('framework/testing/merged-closing-blank.odp');
        (new OdpDeckBuilder)->build(
            $this->fixture('music-template.odp'),
            [
                ['type' => 'source', 'path' => $this->fixture('come-thou-fount.odp')],
                ['type' => 'template_slide', 'index' => 1],
            ],
            $destination,
        );

        $empty = array_column((new OdpInspector)->slides($destination), 'empty');
        $this->assertSame([false, true], array_slice($empty, -2));
    }

    /** PowerPoint crashed on decks whose slides had ids such as "Slide-257" and "Slide-257-2". */
    public function test_merged_slides_have_no_ids(): void
    {
        $template = storage_path('framework/testing/template-with-slide-ids.odp');
        copy($this->fixture('music-template.odp'), $template);
        $zip = new ZipArchive;
        $zip->open($template);
        $slide = 256;
        $zip->addFromString('content.xml', (string) preg_replace_callback(
            '/<draw:page (?![^>]*draw:id=)/',
            function () use (&$slide) {
                return '<draw:page draw:id="Slide-'.$slide++.'" ';
            },
            (string) $zip->getFromName('content.xml'),
        ));
        $zip->close();

        $destination = storage_path('framework/testing/merged-slide-ids.odp');
        (new OdpDeckBuilder)->build(
            $template,
            [['type' => 'template_slide', 'index' => 1], ['type' => 'template_slide', 'index' => 1]],
            $destination,
        );

        [$content] = $this->documents($destination);
        $this->assertSame(2, preg_match_all('/<draw:page [^>]*>/', $content, $slides));
        $this->assertStringNotContainsString(':id=', implode('', $slides[0]));
    }

    private function mergedSongs(): string
    {
        $destination = storage_path('framework/testing/merged-songs.odp');
        (new OdpDeckBuilder)->build(
            $this->fixture('music-template.odp'),
            [
                ['type' => 'template_slide', 'index' => 0],
                ['type' => 'source', 'path' => $this->fixture('kumi-ori.odp')],
                ['type' => 'source', 'path' => $this->fixture('trees-of-the-field.odp')],
                ['type' => 'source', 'path' => $this->fixture('come-thou-fount.odp')],
            ],
            $destination,
        );
        $this->assertReferencesResolve($destination);

        return $destination;
    }

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/slides/'.$name);
    }

    /**
     * @return list<string>
     */
    private function slideTexts(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('content.xml');
        $zip->close();

        preg_match_all('/<draw:page\b.*?<\/draw:page>/s', $xml, $matches);

        return array_map(function (string $page) {
            $text = preg_replace('/<[^>]+>/', ' ', $page) ?? '';

            return trim(preg_replace('/\s+/', ' ', $text) ?? '');
        }, $matches[0]);
    }

    private function assertSettingsFollowPages(string $path): void
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('content.xml');
        $zip->close();

        $settings = strpos($xml, '<presentation:settings');
        $this->assertNotFalse($settings);
        $this->assertGreaterThan(strrpos($xml, '</draw:page>'), $settings);
    }

    private function assertIdsAreUnique(string $path): void
    {
        [$content, $styles] = $this->documents($path);
        preg_match_all('/\s(?:draw|xml):id="([^"]+)"/', $content.$styles, $matches);
        $ids = array_count_values($matches[1]);

        $this->assertSame([], array_keys(array_filter($ids, fn (int $count) => $count > 1)));
    }

    private function assertReferencesResolve(string $path): void
    {
        [$content, $styles] = $this->documents($path);
        $reference = '/\s\w+:((?:parent-)?style-name|text-style-name|master-page-name|presentation-page-layout-name|font-name|fill-image-name|fill-gradient-name|list-style-name|data-style-name)="([^"]+)"/';
        $defined = fn (string $xml) => preg_match_all('/\s(?:style|draw):name="([^"]+)"/', $xml, $names) ? $names[1] : [];

        foreach (['content.xml' => [$content, [...$defined($content), ...$defined($styles)]], 'styles.xml' => [$styles, $defined($styles)]] as $file => [$xml, $names]) {
            preg_match_all($reference, $xml, $matches, PREG_SET_ORDER);
            $missing = array_unique(array_map(
                fn (array $match) => "{$match[1]}={$match[2]}",
                array_filter($matches, fn (array $match) => ! in_array($match[2], $names, true)),
            ));

            $this->assertSame([], array_values($missing), "Dangling references in {$file}");
        }
    }

    private function assertShapesFitSlide(string $path, float $width, float $height): void
    {
        $dom = new DOMDocument;
        $dom->loadXML($this->documents($path)[0]);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('draw', 'urn:oasis:names:tc:opendocument:xmlns:drawing:1.0');
        $xpath->registerNamespace('svg', 'urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0');
        $centimeters = fn (string $value) => (float) $value * match (preg_replace('/[\d.\-]/', '', $value)) {
            'in' => 2.54, 'mm' => 0.1, 'pt' => 2.54 / 72, default => 1.0,
        };

        foreach ($xpath->query('//draw:page/*[@svg:width]') as $shape) {
            $x = $centimeters($shape->getAttribute('svg:x'));
            $y = $centimeters($shape->getAttribute('svg:y'));
            $right = $x + $centimeters($shape->getAttribute('svg:width'));
            $bottom = $y + $centimeters($shape->getAttribute('svg:height'));

            $this->assertTrue(
                $x >= -0.05 && $y >= -0.05 && $right <= $width + 0.05 && $bottom <= $height + 0.05,
                "{$shape->getAttribute('draw:name')} on {$shape->parentNode->getAttribute('draw:name')} spills off the slide.",
            );
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function documents(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $documents = [$zip->getFromName('content.xml'), $zip->getFromName('styles.xml')];
        $zip->close();

        return $documents;
    }

    private function uniqueImageCount(string $path): int
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $hashes = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (str_starts_with($name, 'Pictures/') || str_starts_with($name, 'media/')) {
                $hashes[hash('sha256', $zip->getFromIndex($index))] = true;
            }
        }
        $zip->close();

        return count($hashes);
    }
}
