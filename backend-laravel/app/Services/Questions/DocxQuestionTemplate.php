<?php

namespace App\Services\Questions;

use RuntimeException;
use ZipArchive;

/** Builds a DOCX import template containing supported question formats. */
class DocxQuestionTemplate
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function download()
    {
        abort_unless(class_exists(ZipArchive::class), 503, 'Ekstensi PHP ZipArchive wajib tersedia untuk membuat template DOCX.');

        $path = tempnam(sys_get_temp_dir(), 'niskala-docx-template-');
        if ($path === false) {
            throw new RuntimeException('Tidak dapat menyiapkan berkas template DOCX.');
        }

        $archive = new ZipArchive();
        $opened = $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            @unlink($path);
            throw new RuntimeException('Tidak dapat membuat paket DOCX template.');
        }

        $archive->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $archive->addFromString('_rels/.rels', $this->rootRelationshipsXml());
        $archive->addFromString('word/document.xml', $this->documentXml());
        $archive->addFromString('word/_rels/document.xml.rels', $this->documentRelationshipsXml());
        $archive->close();

        return response()->download(
            $path,
            'TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
        )->deleteFileAfterSend(true);
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>';
    }

    private function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
    }

    private function documentRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>';
    }

    private function documentXml(): string
    {
        $paragraphs = [
            $this->paragraph('TEMPLATE IMPORT SOAL CBT MADRASAH', true),
            $this->paragraph('Panduan singkat: gunakan satu blok untuk setiap soal. Tulis tag tipe soal di awal baris, lalu nomor dan isi soal. Gunakan Kunci Jawaban untuk menandai jawaban benar.'),
            $this->paragraph('Stimulus bersama: tulis kalimat “Bacalah teks berikut untuk menjawab soal nomor 1 dan 2”, letakkan wacana setelahnya, lalu tulis dua soal berurutan.'),
            $this->paragraph('Contoh Stimulus Bersama — Bacalah teks berikut untuk menjawab soal nomor 1 dan 2!'),
            $this->paragraph('Setiap pagi, warga Desa Melati memilah sampah organik dan anorganik. Sampah organik diolah menjadi kompos, sedangkan botol plastik dikumpulkan untuk didaur ulang.'),
            $this->paragraph('1. (PG) Apa manfaat mengolah sampah organik berdasarkan bacaan?'),
            $this->paragraph('A. Menghasilkan kompos'),
            $this->paragraph('B. Menambah sampah plastik'),
            $this->paragraph('C. Mencemari sungai'),
            $this->paragraph('D. Mengurangi tanaman'),
            $this->paragraph('Kunci Jawaban: A'),
            $this->paragraph('2. (PGK. Pilih Dua Jawaban Benar) Kegiatan apa yang sesuai dengan bacaan?'),
            $this->paragraph('☑ A. Memilah sampah organik'),
            $this->paragraph('☐ B. Membuang botol ke sungai'),
            $this->paragraph('☑ C. Mengumpulkan botol plastik untuk didaur ulang'),
            $this->paragraph('☐ D. Mencampur semua jenis sampah'),
            $this->paragraph('Kunci Jawaban: A, C'),
            $this->paragraph('3. (B/S- 3 Pernyataan) Tentukan benar atau salah berdasarkan bacaan.'),
            $this->table([
                ['Pernyataan', 'Benar', 'Salah'],
                ['Sampah organik dapat diolah menjadi kompos.', '☑', '☐'],
                ['Botol plastik dikumpulkan untuk didaur ulang.', '☑', '☐'],
                ['Semua sampah dibuang ke sungai.', '☐', '☑'],
            ]),
            $this->paragraph('Kunci Jawaban: 1 Benar; 2 Benar; 3 Salah'),
            $this->paragraph('4. (MENJODOHKAN) Pasangkan nama kegiatan dengan hasil yang tepat.'),
            $this->paragraph('A. Mengolah sampah organik'),
            $this->paragraph('B. Mendaur ulang botol plastik'),
            $this->paragraph('1. Kompos'),
            $this->paragraph('2. Bahan daur ulang'),
            $this->paragraph('Kunci Jawaban: A-1, B-2'),
            $this->paragraph('5. (ISIAN SINGKAT) Hasil pengolahan sampah organik disebut ....'),
            $this->paragraph('Kunci Jawaban: Kompos'),
            $this->paragraph('6. (URAIAN) Jelaskan dua manfaat memilah sampah bagi lingkungan.'),
            $this->paragraph('Pedoman Jawaban: Mengurangi pencemaran dan memudahkan pengolahan atau daur ulang sampah.'),
            $this->paragraph('Akhir contoh. Hapus atau ganti teks contoh sebelum mengimpor dokumen Anda.'),
        ];

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="' . self::WORD_NS . '"><w:body>'
            . implode('', $paragraphs)
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr>'
            . '</w:body></w:document>';
    }

    private function paragraph(string $text, bool $bold = false): string
    {
        $escaped = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $properties = $bold ? '<w:rPr><w:b/></w:rPr>' : '';

        return '<w:p><w:r>' . $properties . '<w:t xml:space="preserve">' . $escaped . '</w:t></w:r></w:p>';
    }

    private function table(array $rows): string
    {
        $xml = '<w:tbl><w:tblPr><w:tblBorders>'
            . '<w:top w:val="single" w:sz="6" w:space="0" w:color="808080"/>'
            . '<w:left w:val="single" w:sz="6" w:space="0" w:color="808080"/>'
            . '<w:bottom w:val="single" w:sz="6" w:space="0" w:color="808080"/>'
            . '<w:right w:val="single" w:sz="6" w:space="0" w:color="808080"/>'
            . '<w:insideH w:val="single" w:sz="6" w:space="0" w:color="808080"/>'
            . '<w:insideV w:val="single" w:sz="6" w:space="0" w:color="808080"/>'
            . '</w:tblBorders></w:tblPr><w:tblGrid>'
            . '<w:gridCol w:w="7200"/><w:gridCol w:w="1800"/><w:gridCol w:w="1800"/>'
            . '</w:tblGrid>';

        foreach ($rows as $rowIndex => $row) {
            $xml .= '<w:tr>';
            foreach ($row as $cell) {
                $escaped = htmlspecialchars((string) $cell, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $bold = $rowIndex === 0 ? '<w:rPr><w:b/></w:rPr>' : '';
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="3600" w:type="dxa"/></w:tcPr>'
                    . '<w:p><w:r>' . $bold . '<w:t xml:space="preserve">' . $escaped . '</w:t></w:r></w:p></w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml . '</w:tbl>';
    }
}
