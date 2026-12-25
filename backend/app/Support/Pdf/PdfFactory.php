<?php

namespace App\Support\Pdf;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * STEP 19: mPDF (GPL-2.0-only) set up for EcoCycle documents: A4, DejaVu Sans for Latin text,
 * Lohit Bengali (SIL OFL 1.1) for Bangla runs (found automatically), temp files in storage.
 */
final class PdfFactory
{
    /**
     * Runs `$build` with PHP warnings from mPDF's own files ignored. mPDF reads every glyph of a
     * font and some glyphs (here in Noto Sans Bengali) have no character: plain PHP only warns and
     * mPDF carries on, but Laravel turns warnings into exceptions. Warnings from any other file
     * still go to Laravel.
     *
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    public static function quietly(callable $build): mixed
    {
        $vendor = base_path('vendor'.DIRECTORY_SEPARATOR.'mpdf');
        $previous = set_error_handler(function (int $no, string $msg, string $file = '', int $line = 0) use (&$previous, $vendor) {
            if (in_array($no, [E_WARNING, E_NOTICE, E_DEPRECATED, E_USER_DEPRECATED], true) && str_starts_with($file, $vendor)) {
                return true;
            }

            return $previous ? $previous($no, $msg, $file, $line) : false;
        });
        try {
            return $build();
        } finally {
            restore_error_handler();
        }
    }

    public static function make(string $title): Mpdf
    {
        $defaults = (new ConfigVariables)->getDefaults();
        $fonts = (new FontVariables)->getDefaults();
        $tmp = storage_path('app/mpdf-tmp');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }
        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 18, 'margin_bottom' => 18, 'margin_left' => 15, 'margin_right' => 15,
            'tempDir' => $tmp,
            'fontDir' => array_merge($defaults['fontDir'], [resource_path('fonts')]),
            'fontdata' => $fonts['fontdata'] + [
                'lohitbengali' => ['R' => 'Lohit-Bengali.ttf', 'useOTL' => 0xFF],
            ],
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'languageToFont' => new BanglaLanguageToFont,
        ]);
        $pdf->SetTitle($title);
        $pdf->SetCreator('EcoCycle');

        return $pdf;
    }
}
