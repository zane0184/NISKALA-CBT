<?php

namespace App\Services\Questions;

class DocxQuestionTemplate
{
    public function download()
    {
        $path = resource_path('templates/TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx');

        abort_unless(is_file($path) && is_readable($path), 503, 'Template Import Soal DOCX belum tersedia pada server.');

        return response()->download(
            $path,
            'TEMPLATE_IMPORT_SOAL_CBT_MADRASAH.docx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
        );
    }
}
