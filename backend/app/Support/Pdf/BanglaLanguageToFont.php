<?php

namespace App\Support\Pdf;

use Mpdf\Language\LanguageToFont;

/**
 * STEP 19: mPDF picks a font per language after it marks each run of text with its script
 * (autoScriptToLang). Bengali text uses Lohit Bengali 2.91.5 (SIL OFL 1.1, resources/fonts) with
 * OpenType shaping (Noto Sans Bengali v2/v3 use lookups mPDF 8 cannot read), so joined letters (conjuncts) and the ৳ sign come out right.
 */
class BanglaLanguageToFont extends LanguageToFont
{
    public function getLanguageOptions($llcc, $adobeCJK)
    {
        $tags = explode('-', (string) $llcc);
        if (in_array(strtolower($tags[0]), ['bn', 'ben'], true)) {
            return [false, 'lohitbengali'];
        }

        return parent::getLanguageOptions($llcc, $adobeCJK);
    }
}
