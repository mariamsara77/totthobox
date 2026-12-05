<?php

namespace App\Services\Ai;

/**
 * সাধারণ প্রশ্ন (কেমন আছো, তুমি কে, বাংলাদেশের রাজধানী...) এর জন্য
 * তাৎক্ষণিক, নির্ভুল, মডেল-ছাড়া উত্তর।
 *
 * Alt সিনট্যাক্স (প্রতিটি group-এ যেকোনো একটি মিললেই group পাস):
 *  - 'kemon'     → Banglish canonical key বা exact টোকেন (ইংরেজি/বাংলা)
 *  - 'বাংলাদেশ*' → বাংলা প্রিফিক্স ম্যাচ (বাংলাদেশের, বাংলাদেশে ...)
 */
class LocalFaqService
{
    public function __construct(private readonly BanglishNormalizer $normalizer) {}

    public function match(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $tokens = $this->normalizer->tokens($text);
        $count  = count($tokens);

        if ($count === 0 || $count > 9) {
            return null;
        }

        $tokenSet = array_flip($tokens);
        $canonSet = array_flip($this->normalizer->canonicalTokens($text));

        foreach ($this->rules() as $rule) {
            if ($count > ($rule['max'] ?? 9)) {
                continue;
            }

            $matched = true;
            foreach ($rule['all'] as $group) {
                if (! $this->groupMatches($group, $tokens, $tokenSet, $canonSet)) {
                    $matched = false;
                    break;
                }
            }

            if ($matched) {
                return $rule['answer'];
            }
        }

        return null;
    }

    private function groupMatches(array $group, array $tokens, array $tokenSet, array $canonSet): bool
    {
        foreach ($group as $alt) {
            if (str_ends_with($alt, '*')) {
                $prefix = rtrim($alt, '*');
                foreach ($tokens as $token) {
                    if (str_starts_with($token, $prefix)) {
                        return true;
                    }
                }
                continue;
            }

            if (isset($canonSet[$alt]) || isset($tokenSet[$alt])) {
                return true;
            }
        }

        return false;
    }

    private function rules(): array
    {
        $identity = "আমি **তথ্যবক্স এআই** — totthobox.com-এর ডিজিটাল সহায়তাকারী। "
            . "বাংলাদেশ, ইসলাম, স্বাস্থ্য, শিক্ষা সহ নানা বিষয়ে আপনাকে সাহায্য করতে পারি।";

        return [
            // ---------- চিটচ্যাট ----------
            [
                'max' => 5,
                'all' => [['assalamualaikum', 'assalamu', 'aslamualaikum', 'salam', 'আসসালামু*', 'সালাম*']],
                'answer' => 'ওয়ালাইকুম আসসালাম! আমি তথ্যবক্স এআই। বলুন, কীভাবে সাহায্য করতে পারি?',
            ],
            [
                'max' => 6,
                'all' => [
                    ['kemon', 'কেমন', 'how'],
                    ['acho', 'আছো', 'আছেন', 'আছ', 'are', 'ache'],
                ],
                'answer' => 'আমি ভালো আছি, ধন্যবাদ! 😊 আপনি কেমন আছেন? আমি আপনাকে কীভাবে সাহায্য করতে পারি?',
            ],
            [
                'max' => 5,
                'all' => [
                    ['tomar', 'apnar', 'তোমার', 'আপনার', 'your'],
                    ['nam', 'নাম', 'name'],
                ],
                'answer' => $identity,
            ],
            [
                'max' => 5,
                'all' => [
                    ['ke', 'কে', 'who'],
                    ['tumi', 'apni', 'তুমি', 'আপনি', 'you'],
                ],
                'answer' => $identity,
            ],
            [
                'max' => 4,
                'all' => [['dhonnobad', 'thanks', 'thank', 'thx', 'ধন্যবাদ*', 'শুকরিয়া']],
                'answer' => 'আপনাকেও ধন্যবাদ! আর কিছু জানতে চাইলে জিজ্ঞেস করুন।',
            ],
            [
                'max' => 3,
                'all' => [['hi', 'hello', 'hey', 'হ্যালো', 'হাই', 'হেই']],
                'answer' => 'হ্যালো! 😊 আমি তথ্যবক্স এআই। বলুন, কীভাবে সাহায্য করতে পারি?',
            ],
            [
                'max' => 4,
                'all' => [['bye', 'goodbye', 'বিদায়', 'হাফেজ']],
                'answer' => 'ধন্যবাদ! আবার দেখা হবে। ভালো থাকবেন। 👋',
            ],

            // ---------- বাংলাদেশ: সাধারণ তথ্য ----------
            [
                'max' => 7,
                'all' => [
                    ['rajdhani', 'রাজধানী*', 'capital'],
                    ['bangladesh', 'বাংলাদেশ*'],
                ],
                'answer' => 'বাংলাদেশের রাজধানী **ঢাকা**। এটি দেশের বৃহত্তম শহর এবং রাজনৈতিক, অর্থনৈতিক ও সাংস্কৃতিক কেন্দ্র।',
            ],
            [
                'max' => 7,
                'all' => [
                    ['bhasha', 'ভাষা*', 'language'],
                    ['bangladesh', 'বাংলাদেশ*', 'jatiyo', 'জাতীয়*', 'রাষ্ট্র*'],
                ],
                'answer' => 'বাংলাদেশের রাষ্ট্রভাষা **বাংলা**।',
            ],
            [
                'max' => 7,
                'all' => [
                    ['mudra', 'মুদ্রা*', 'টাকা', 'currency'],
                    ['bangladesh', 'বাংলাদেশ*'],
                ],
                'answer' => 'বাংলাদেশের মুদ্রার নাম **টাকা** (BDT, ৳)।',
            ],
            [
                'max' => 8,
                'all' => [
                    ['shadhinota', 'স্বাধীন*', 'independence'],
                    ['kobe', 'কবে', 'date', 'tarikh', 'when', 'তারিখ'],
                ],
                'answer' => 'বাংলাদেশ ১৯৭১ সালের **২৬ মার্চ** স্বাধীনতা ঘোষণা করে এবং **১৬ ডিসেম্বর** ১৯৭১ বিজয় অর্জন করে।',
            ],
            [
                'max' => 7,
                'all' => [
                    ['jatiyo', 'জাতীয়*', 'national'],
                    ['shongit', 'সংগীত', 'সঙ্গীত', 'anthem', 'song'],
                ],
                'answer' => 'বাংলাদেশের জাতীয় সংগীত **"আমার সোনার বাংলা"**। এটি রচনা করেছেন রবীন্দ্রনাথ ঠাকুর।',
            ],
            [
                'max' => 6,
                'all' => [
                    ['jatiyo', 'জাতীয়*', 'national'],
                    ['ful', 'ফুল', 'flower'],
                ],
                'answer' => 'বাংলাদেশের জাতীয় ফুল **শাপলা**।',
            ],
            [
                'max' => 6,
                'all' => [
                    ['jatiyo', 'জাতীয়*', 'national'],
                    ['fol', 'ফল', 'fruit'],
                ],
                'answer' => 'বাংলাদেশের জাতীয় ফল **কাঁঠাল**।',
            ],
            [
                'max' => 6,
                'all' => [
                    ['jatiyo', 'জাতীয়*', 'national'],
                    ['pakhi', 'পাখি', 'bird'],
                ],
                'answer' => 'বাংলাদেশের জাতীয় পাখি **দোয়েল**।',
            ],
            [
                'max' => 6,
                'all' => [
                    ['jatiyo', 'জাতীয়*', 'national'],
                    ['pashu', 'পশু', 'prani', 'প্রাণী', 'animal'],
                ],
                'answer' => 'বাংলাদেশের জাতীয় পশু **রয়েল বেঙ্গল টাইগার**।',
            ],
            [
                'max' => 6,
                'all' => [
                    ['jatiyo', 'জাতীয়*', 'national'],
                    ['mach', 'মাছ', 'fish'],
                ],
                'answer' => 'বাংলাদেশের জাতীয় মাছ **ইলিশ**।',
            ],
            [
                'max' => 8,
                'all' => [
                    ['bibhag', 'বিভাগ*', 'division', 'divisions'],
                    ['koyta', 'koto', 'কয়টি', 'কতটি', 'কয়টা', 'কত', 'how', 'many'],
                ],
                'answer' => 'বাংলাদেশে মোট **৮টি** প্রশাসনিক বিভাগ আছে: ঢাকা, চট্টগ্রাম, রাজশাহী, খুলনা, বরিশাল, সিলেট, রংপুর ও ময়মনসিংহ।',
            ],
            [
                'max' => 8,
                'all' => [
                    ['jela', 'জেলা*', 'district', 'districts'],
                    ['koyta', 'koto', 'কয়টি', 'কতটি', 'কয়টা', 'কত', 'how', 'many'],
                ],
                'answer' => 'বাংলাদেশে মোট **৬৪টি** জেলা আছে।',
            ],
        ];
    }
}