<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use DOMElement;
use DOMNode;
use Symfony\Component\DomCrawler\Crawler;

class LpseHtmlParser
{
    /**
     * Parse archived LPSE SPSE v4 procurement detail HTML into a normalized associative array of raw fields.
     *
     * @return array{
     *     kode_paket: ?string,
     *     tahun: ?int,
     *     nama: ?string,
     *     jenis: ?string,
     *     metode: ?string,
     *     pagu: ?string,
     *     hps: ?string,
     *     harga_terkoreksi: ?string,
     *     nilai_kontrak: ?string,
     *     status: ?string,
     *     instansi: ?string,
     *     satker: ?string,
     *     sumber_dana: ?string,
     *     ppk: ?string,
     *     lokasi_text: ?string,
     *     jadwal_mulai: ?string,
     *     jadwal_selesai: ?string,
     *     penyedia_nama: ?string,
     *     penyedia_npwp: ?string,
     *     sumber_url: string
     * }
     */
    public function parseDetailHtml(string $html, string $sourceUrl): array
    {
        $result = [
            'kode_paket' => null,
            'tahun' => null,
            'nama' => null,
            'jenis' => null,
            'metode' => null,
            'pagu' => null,
            'hps' => null,
            'harga_terkoreksi' => null,
            'nilai_kontrak' => null,
            'status' => null,
            'instansi' => null,
            'satker' => null,
            'sumber_dana' => null,
            'ppk' => null,
            'lokasi_text' => null,
            'jadwal_mulai' => null,
            'jadwal_selesai' => null,
            'penyedia_nama' => null,
            'penyedia_npwp' => null,
            'sumber_url' => $sourceUrl,
        ];

        if (trim($html) === '') {
            return $this->applyUrlFallbacks($result, $sourceUrl);
        }

        $previousLibxml = libxml_use_internal_errors(true);

        try {
            $crawler = new Crawler;
            $crawler->addHtmlContent($html, 'UTF-8');

            $crawler->filter('table tr')->each(function (Crawler $tr) use (&$result): void {
                $rowElement = $tr->getNode(0);
                if (! $rowElement instanceof DOMElement) {
                    return;
                }

                $cells = $this->extractDirectCells($rowElement);
                $cellCount = count($cells);

                if ($cellCount < 2) {
                    return;
                }

                // Support 2-column (th|td + td) and 4-column (th + td + th + td) SPSE detail rows
                for ($i = 0; $i + 1 < $cellCount; $i += 2) {
                    $labelCell = $cells[$i];
                    $valueCell = $cells[$i + 1];

                    $labelTag = strtolower($labelCell->nodeName);
                    $valueTag = strtolower($valueCell->nodeName);

                    if ($i > 0 && $labelTag !== 'th') {
                        break;
                    }

                    if ($cellCount > 2 && $labelTag !== 'th') {
                        break;
                    }

                    if ($valueTag !== 'td') {
                        break;
                    }

                    $label = $this->normalizeLabel($this->extractNodeText($labelCell));
                    if ($label === '') {
                        continue;
                    }

                    $this->mapRowField($label, $valueCell, $result);
                }
            });
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousLibxml);
        }

        return $this->applyUrlFallbacks($result, $sourceUrl);
    }

    /**
     * @return list<DOMElement>
     */
    private function extractDirectCells(DOMElement $tr): array
    {
        $cells = [];
        foreach ($tr->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->nodeName), ['th', 'td'], true)) {
                $cells[] = $child;
            }
        }

        return $cells;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function mapRowField(string $label, DOMElement $valueCell, array &$result): void
    {
        if (str_contains($label, 'rencana umum pengadaan') || $label === 'rup') {
            $nestedSumberDana = $this->extractNestedTableColumn($valueCell, 'sumber dana');
            if ($nestedSumberDana !== null && $result['sumber_dana'] === null) {
                $result['sumber_dana'] = $nestedSumberDana;
            }

            return;
        }

        $value = $this->extractValueText($valueCell);
        if ($value === null) {
            return;
        }

        $directFieldMap = [
            'kode tender' => 'kode_paket',
            'kode lelang' => 'kode_paket',
            'kode paket' => 'kode_paket',
            'nama tender' => 'nama',
            'nama paket' => 'nama',
            'nama pekerjaan' => 'nama',
            'kategori' => 'jenis',
            'jenis pengadaan' => 'jenis',
            'jenis pekerjaan' => 'jenis',
            'sistem pengadaan' => 'metode',
            'metode pengadaan' => 'metode',
            'metode pemilihan' => 'metode',
            'tahap tender saat ini' => 'status',
            'tahap saat ini' => 'status',
            'status tender' => 'status',
            'status paket' => 'status',
            'k/l/pd' => 'instansi',
            'klpd' => 'instansi',
            'instansi' => 'instansi',
            'nama instansi' => 'instansi',
            'satuan kerja' => 'satker',
            'satker' => 'satker',
            'sumber dana' => 'sumber_dana',
            'nilai pagu paket' => 'pagu',
            'pagu' => 'pagu',
            'pagu anggaran' => 'pagu',
            'nilai hps paket' => 'hps',
            'hps' => 'hps',
            'nilai hps' => 'hps',
            'nilai kontrak' => 'nilai_kontrak',
            'harga kontrak' => 'nilai_kontrak',
            'harga negosiasi' => 'nilai_kontrak',
            'nilai penawaran terkoreksi' => 'harga_terkoreksi',
            'pejabat pembuat komitmen' => 'ppk',
            'nama ppk' => 'ppk',
            'ppk' => 'ppk',
            'lokasi pekerjaan' => 'lokasi_text',
            'lokasi' => 'lokasi_text',
            'jadwal mulai' => 'jadwal_mulai',
            'tanggal mulai' => 'jadwal_mulai',
            'jadwal selesai' => 'jadwal_selesai',
            'tanggal selesai' => 'jadwal_selesai',
            'nama pemenang' => 'penyedia_nama',
            'pemenang' => 'penyedia_nama',
            'nama penyedia' => 'penyedia_nama',
            'npwp pemenang' => 'penyedia_npwp',
            'npwp penyedia' => 'penyedia_npwp',
            'npwp' => 'penyedia_npwp',
        ];

        if (isset($directFieldMap[$label])) {
            $targetKey = $directFieldMap[$label];
            if ($result[$targetKey] === null) {
                $result[$targetKey] = $value;
            }

            return;
        }

        if ($label === 'tahun anggaran') {
            if (preg_match('/\b(20\d{2})\b/', $value, $matches) === 1) {
                $result['tahun'] = (int) $matches[1];
            }

            if ($result['sumber_dana'] === null) {
                $fundingCandidate = trim((string) preg_replace('/\b20\d{2}\b/', '', $value));
                if ($fundingCandidate !== '') {
                    $result['sumber_dana'] = $fundingCandidate;
                }
            }

            return;
        }

        if ($label === 'tanggal pembuatan' && $result['tahun'] === null) {
            if (preg_match('/\b(20\d{2})\b/', $value, $matches) === 1) {
                $result['tahun'] = (int) $matches[1];
            }
        }
    }

    private function extractNestedTableColumn(DOMElement $cell, string $targetHeader): ?string
    {
        $crawler = new Crawler($cell);
        $tables = $crawler->filter('table');
        if ($tables->count() === 0) {
            return null;
        }

        $headerIndex = null;
        $tables->first()->filter('tr')->each(function (Crawler $tr) use (&$headerIndex, $targetHeader, &$found): void {
            if (isset($found)) {
                return;
            }

            $ths = $tr->filter('th');
            if ($ths->count() > 0) {
                $ths->each(function (Crawler $th, int $idx) use (&$headerIndex, $targetHeader): void {
                    if ($this->normalizeLabel($th->text('')) === $targetHeader) {
                        $headerIndex = $idx;
                    }
                });

                return;
            }

            if ($headerIndex !== null) {
                $tds = $tr->filter('td');
                if ($tds->count() > $headerIndex) {
                    $candidate = $this->cleanText($tds->eq($headerIndex)->text(''));
                    if ($candidate !== null && $candidate !== '-') {
                        $found = $candidate;
                    }
                }
            }
        });

        return $found ?? null;
    }

    private function extractValueText(DOMElement $cell): ?string
    {
        $crawler = new Crawler($cell);
        $listItems = $crawler->filter('ul > li, ol > li');

        if ($listItems->count() > 0) {
            $parts = [];
            $listItems->each(function (Crawler $li) use (&$parts): void {
                $liNode = $li->getNode(0);
                if (! $liNode instanceof DOMNode) {
                    return;
                }
                $text = $this->cleanText($this->extractNodeText($liNode));
                if ($text !== null) {
                    $parts[] = $text;
                }
            });

            return $parts === [] ? null : implode(', ', $parts);
        }

        return $this->cleanText($this->extractNodeText($cell));
    }

    private function extractNodeText(DOMNode $node): string
    {
        $buffer = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $buffer .= $child->nodeValue;

                continue;
            }

            if ($child instanceof DOMElement) {
                $tag = strtolower($child->nodeName);
                if (in_array($tag, ['table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'script', 'style'], true)) {
                    continue;
                }

                if ($tag === 'br' || $tag === 'hr') {
                    $buffer .= ' ';

                    continue;
                }

                if (in_array($tag, ['p', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                    $buffer .= ' '.$this->extractNodeText($child).' ';

                    continue;
                }

                $buffer .= $this->extractNodeText($child);
            }
        }

        return $buffer;
    }

    private function normalizeLabel(string $label): string
    {
        $cleaned = $this->cleanText($label) ?? '';

        return mb_strtolower(rtrim($cleaned, ':'));
    }

    private function cleanText(string $text): ?string
    {
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text;
        $trimmed = trim($collapsed);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function applyUrlFallbacks(array $result, string $sourceUrl): array
    {
        if ($result['kode_paket'] === null && preg_match('#/lelang/([A-Za-z0-9_-]+)#', $sourceUrl, $matches) === 1) {
            $result['kode_paket'] = $matches[1];
        }

        return $result;
    }
}
