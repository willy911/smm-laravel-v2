<?php

namespace Tests\Unit;

use App\Services\General\Service\ProviderServicesFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Uji mode scrape "html" pada ProviderServicesFetcher tanpa boot Laravel:
 * kedua method yang diuji murni (tanpa database/HTTP).
 */
class ProviderServicesFetcherHtmlScrapeTest extends TestCase
{
    public function test_build_regex_returns_null_when_id_token_missing()
    {
        $this->assertNull(
            ProviderServicesFetcher::buildDescriptionPatternRegex('<span>{desc}</span>')
        );
    }

    public function test_build_regex_returns_null_when_desc_token_missing()
    {
        $this->assertNull(
            ProviderServicesFetcher::buildDescriptionPatternRegex('<span id="serviceDesc{id}"></span>')
        );
    }

    public function test_build_regex_returns_null_when_both_tokens_missing()
    {
        $this->assertNull(
            ProviderServicesFetcher::buildDescriptionPatternRegex('<span>literal only</span>')
        );
    }

    public function test_build_regex_uses_default_id_pattern_and_named_groups()
    {
        $regex = ProviderServicesFetcher::buildDescriptionPatternRegex(
            '<span id="serviceDesc{id}" class="d-none">{desc}</span>'
        );

        $this->assertNotNull($regex);
        $this->assertStringStartsWith('~', $regex);
        $this->assertStringEndsWith('~s', $regex);

        // Default id_pattern = \d+ dan grup bernama id/desc tersedia.
        $this->assertSame(1, preg_match(
            $regex,
            '<span id="serviceDesc42" class="d-none">Isi</span>',
            $matches
        ));
        $this->assertSame('42', $matches['id']);
        $this->assertSame('Isi', $matches['desc']);

        // Bukan digit -> tidak cocok (membuktikan id_pattern default \d+ dipakai).
        $this->assertSame(0, preg_match(
            $regex,
            '<span id="serviceDescabc" class="d-none">Isi</span>'
        ));
    }

    public function test_extracts_sl_style_descriptions()
    {
        $body = '<span id="serviceDesc591" class="d-none">Halo<br /> Dunia</span>'
            . '<span id="serviceDesc592" class="d-none">  </span>';

        $pattern = '<span id="serviceDesc{id}" class="d-none">{desc}</span>';

        $map = ProviderServicesFetcher::extractDescriptionsByPattern($body, $pattern);

        $this->assertArrayHasKey('591', $map);
        $this->assertStringContainsString('Halo', $map['591']);
        $this->assertStringContainsString('Dunia', $map['591']);

        // Isi whitespace dipertahankan apa adanya (normalisasi bukan tanggung jawab method ini).
        $this->assertArrayHasKey('592', $map);
        $this->assertSame('  ', $map['592']);
    }

    public function test_extracts_globalsmm_style_with_wildcard_token()
    {
        $body = '<div class="service-public-data" id="service-public-data-702" style="display:none;">'
            . '<div data-title>X</div><div data-desc>Isi 702</div>';

        $pattern = '<div class="service-public-data" id="service-public-data-{id}"{*}<div data-desc>{desc}</div>';

        $map = ProviderServicesFetcher::extractDescriptionsByPattern($body, $pattern);

        $this->assertArrayHasKey('702', $map);
        $this->assertSame('Isi 702', $map['702']);
    }

    public function test_first_occurrence_wins_for_duplicate_ids()
    {
        $body = '<span id="serviceDesc10" class="d-none">Pertama</span>'
            . '<span id="serviceDesc10" class="d-none">Kedua</span>';

        $pattern = '<span id="serviceDesc{id}" class="d-none">{desc}</span>';

        $map = ProviderServicesFetcher::extractDescriptionsByPattern($body, $pattern);

        $this->assertCount(1, $map);
        $this->assertSame('Pertama', $map['10']);
    }

    public function test_literal_regex_characters_are_escaped()
    {
        // Pattern valid tanpa {id} tidak mungkin; uji escape lewat pattern ber-{id}.
        $patternWithoutId = '<p class="a?b">{desc}</p>';

        $patternWithId = '<p class="a?b" data-id="{id}">{desc}</p>';
        $matchingBody = '<p class="a?b" data-id="7">cocok</p>';
        $nonMatchingBody = '<p class="aXb" data-id="7">tidak cocok</p>';

        $matched = ProviderServicesFetcher::extractDescriptionsByPattern($matchingBody, $patternWithId);
        $this->assertSame('cocok', $matched['7']);

        // Karakter "?" dan "." tidak boleh berperilaku sebagai regex pada teks literal.
        $this->assertSame(
            [],
            ProviderServicesFetcher::extractDescriptionsByPattern($nonMatchingBody, $patternWithId)
        );

        // Pattern tanpa {id} dianggap tidak valid -> tidak ada ekstraksi.
        $this->assertSame(
            [],
            ProviderServicesFetcher::extractDescriptionsByPattern($matchingBody, $patternWithoutId)
        );
    }

    public function test_extract_returns_empty_when_pattern_invalid()
    {
        $this->assertSame(
            [],
            ProviderServicesFetcher::extractDescriptionsByPattern('<p>x</p>', '{desc}')
        );
    }

    public function test_build_regex_returns_null_for_duplicate_tokens()
    {
        // Dua named group dengan nama sama ditolak PCRE; kita tolak lebih awal.
        $this->assertNull(
            ProviderServicesFetcher::buildDescriptionPatternRegex('<b id="{id}">x</b><b id="{id}">{desc}</b>')
        );
        $this->assertNull(
            ProviderServicesFetcher::buildDescriptionPatternRegex('<b id="{id}">{desc}</b><i>{desc}</i>')
        );
        $this->assertSame(
            [],
            ProviderServicesFetcher::extractDescriptionsByPattern(
                '<b id="1">A</b><b id="1">B</b>',
                '<b id="{id}">x</b><b id="{id}">{desc}</b>'
            )
        );
    }

    public function test_broken_id_pattern_falls_back_and_never_warns()
    {
        $body = '<b id="11">Halo</b>';

        // id_pattern tidak valid (kurung tak tertutup) -> fallback ke \d+, tanpa warning.
        $map = ProviderServicesFetcher::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '(unclosed');
        $this->assertSame(['11' => 'Halo'], $map);

        // id_pattern yang membawa named group sendiri juga diabaikan.
        $map = ProviderServicesFetcher::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '(?<x>\\d+)');
        $this->assertSame(['11' => 'Halo'], $map);

        // id_pattern kosong -> default \d+.
        $map = ProviderServicesFetcher::extractDescriptionsByPattern($body, '<b id="{id}">{desc}</b>', '');
        $this->assertSame(['11' => 'Halo'], $map);
    }
}
