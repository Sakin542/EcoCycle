<?php

namespace Database\Seeders;

use App\Models\ModerationWord;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 20: a SHORT starter list for the automatic text check, in English, Bangla and Banglish.
 * Every word is marked needs_review so the owner checks it on the admin word list page. Words are
 * added once (firstOrCreate on term + category): admins' changes and switched-off words are kept.
 */
class ModerationWordSeeder extends Seeder
{
    /** category => [term, language, points] */
    public const WORDS = [
        'payment' => [
            ['advance payment', 'en', 3], ['advance', 'en', 2], ['send money', 'en', 3], ['bkash', 'en', 2], ['bikash', 'banglish', 2], ['bkash number', 'en', 3],
            ['nagad number', 'en', 3], ['agrim', 'banglish', 3], ['অগ্রিম', 'bn', 3], ['বিকাশ', 'bn', 2], ['বিকাশ নম্বর', 'bn', 3], ['নগদ নম্বর', 'bn', 3],
            ['টাকা পাঠান', 'bn', 3], ['taka pathan', 'banglish', 3], ['registration fee', 'en', 3], ['processing fee', 'en', 3],
        ],
        'code' => [
            ['otp', 'en', 1], ['pin', 'en', 1], ['verification code', 'en', 1], ['code', 'en', 1], ['ওটিপি', 'bn', 1], ['কোড', 'bn', 1], ['পিন', 'bn', 1],
        ],
        'contact' => [
            ['call me', 'en', 3], ['inbox me', 'en', 3], ['phone number', 'en', 3], ['amar number', 'banglish', 3], ['আমার নম্বর', 'bn', 3], ['ফোন করুন', 'bn', 3],
        ],
        'price' => [
            ['price', 'en', 3], ['dam', 'banglish', 3], ['দাম', 'bn', 3], ['for sale', 'en', 3], ['বিক্রি', 'bn', 3], ['bikri', 'banglish', 3],
        ],
        'forbidden' => [
            ['gun', 'en', 3], ['pistol', 'en', 3], ['bullet', 'en', 3], ['weapon', 'en', 3], ['explosive', 'en', 3], ['bomb', 'en', 3],
            ['drug', 'en', 3], ['yaba', 'banglish', 3], ['ইয়াবা', 'bn', 3], ['ganja', 'banglish', 3], ['গাঁজা', 'bn', 3], ['heroin', 'en', 3],
            ['loose battery', 'en', 3], ['damaged battery', 'en', 3], ['leaking battery', 'en', 3], ['battery acid', 'en', 3], ['lead acid battery', 'en', 3],
            ['pesticide', 'en', 3], ['কীটনাশক', 'bn', 3], ['acid', 'en', 3], ['এসিড', 'bn', 3], ['medicine', 'en', 3], ['ওষুধ', 'bn', 3], ['syringe', 'en', 3],
            ['expired food', 'en', 3], ['used diaper', 'en', 3], ['used sanitary', 'en', 3],
        ],
        'offensive' => [
            ['fuck', 'en', 3], ['shit', 'en', 3], ['bitch', 'en', 3], ['bastard', 'en', 3], ['ass', 'en', 3], ['idiot', 'en', 2],
            ['harami', 'banglish', 3], ['হারামি', 'bn', 3], ['kutta', 'banglish', 3], ['কুত্তা', 'bn', 3], ['shala', 'banglish', 2], ['শালা', 'bn', 2],
        ],
    ];

    public function run(): void
    {
        if (! Schema::hasTable('moderation_words')) {
            return;
        }
        foreach (self::WORDS as $category => $words) {
            foreach ($words as [$term, $language, $points]) {
                $w = ModerationWord::query()->where('term', $term)->where('category', $category)->first();
                if ($w) {
                    continue;
                }
                $w = new ModerationWord(['term' => $term, 'language' => $language, 'category' => $category, 'points' => $points, 'active' => true]);
                $w->forceFill(['needs_review' => true])->save();
            }
        }
    }
}
