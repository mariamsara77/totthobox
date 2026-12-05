<?php

namespace App\Services\Ai;

/**
 * Banglish (ইংরেজি অক্ষরে বাংলা) বোঝার জন্য হালকা rule-based লেয়ার।
 *
 * কাজ:
 *  - ভাষা চেনা: bn (বাংলা হরফ) | banglish | en
 *  - বানানের ভিন্নতা এক করা (valo/bhalo/balo → valo)
 *  - ছোট মডেলকে "word hints" দেওয়া (kothay = where)
 *  - DB সার্চের জন্য Banglish শব্দ থেকে বাংলা keyword বের করা
 */
class BanglishNormalizer
{
    /** শুধু এগুলো একা থাকলে Banglish ধরা হয় না (ইংরেজিতেও মিলে যেতে পারে) */
    private const WEAK = ['na', 'ei', 'ke', 'kon', 'ki', 'ar', 'ache', 'kar', 'eta', 'ota', 'hoy', 'kor', 'ekta'];

    private const BN_STOP = [
        'কি', 'কী', 'কে', 'কোন', 'কোনো', 'এবং', 'বা', 'আর', 'যে', 'যা', 'এই', 'সেই',
        'আমার', 'আমি', 'তুমি', 'আপনি', 'তোমার', 'আপনার', 'করে', 'করা', 'হয়', 'হবে', 'থেকে',
        'জন্য', 'আছে', 'দাও', 'দেখাও', 'কেমন', 'কোথায়', 'কত', 'কেন', 'না', 'আছো', 'আছেন',
        'একটা', 'একটি', 'বলো', 'বলুন', 'সম্পর্কে', 'বিষয়ে', 'কীভাবে', 'কিভাবে', 'কবে', 'কখন',
    ];

    private const EN_STOP = [
        'the', 'is', 'are', 'was', 'what', 'how', 'when', 'where', 'which', 'who', 'why', 'about',
        'for', 'with', 'and', 'you', 'your', 'show', 'send', 'give', 'tell', 'please', 'can',
        'this', 'that', 'from', 'www', 'http', 'https', 'com',
    ];

    /**
     * canonical => [english, bengali, isTerm, variants[]]
     * isTerm = true হলে এটি বিষয়বস্তু-শব্দ (noun), DB সার্চ ও অনুবাদ glossary-তে কাজে লাগে।
     */
    private const LEXICON = [
        // ---------- প্রশ্ন/ক্রিয়া/সর্বনাম ----------
        'ami'       => ['I', 'আমি', false, ['ami', 'amii']],
        'amar'      => ['my', 'আমার', false, ['amar', 'aamar']],
        'amake'     => ['me', 'আমাকে', false, ['amake']],
        'tumi'      => ['you', 'তুমি', false, ['tumi', 'tui', 'tmi']],
        'tomar'     => ['your', 'তোমার', false, ['tomar', 'tor', 'tumar']],
        'apni'      => ['you (formal)', 'আপনি', false, ['apni', 'aponi']],
        'apnar'     => ['your (formal)', 'আপনার', false, ['apnar', 'aponar']],
        'kemon'     => ['how (are/is)', 'কেমন', false, ['kemon', 'kmn', 'kemn']],
        'acho'      => ['are (you)', 'আছো', false, ['acho', 'achho', 'aso', 'achen', 'achhen', 'asen']],
        'ki'        => ['what', 'কি', false, ['ki', 'kii']],
        'kothay'    => ['where', 'কোথায়', false, ['kothay', 'kothai', 'kothae', 'kotha', 'kuthay']],
        'keno'      => ['why', 'কেন', false, ['keno', 'kno', 'kenu']],
        'kivabe'    => ['how (method)', 'কীভাবে', false, ['kivabe', 'kibhabe', 'kemne', 'kibabe', 'kivhabe']],
        'kobe'      => ['when (date)', 'কবে', false, ['kobe', 'kobey']],
        'kokhon'    => ['when (time)', 'কখন', false, ['kokhon', 'kkhon', 'kokhono']],
        'koto'      => ['how much/many', 'কত', false, ['koto', 'kto', 'kotto']],
        'koyta'     => ['how many', 'কয়টি', false, ['koyta', 'koita', 'koyti']],
        'ke'        => ['who', 'কে', false, ['ke', 'kay']],
        'kon'       => ['which', 'কোন', false, ['kon', 'kun']],
        'kar'       => ['whose', 'কার', false, ['kar']],
        'bolo'      => ['tell', 'বলো', false, ['bolo', 'bolun', 'bolen', 'bolbe']],
        'dao'       => ['give', 'দাও', false, ['dao', 'dawo', 'daw']],
        'dekhao'    => ['show', 'দেখাও', false, ['dekhao', 'dekhan', 'dekhaw']],
        'likho'     => ['write', 'লিখো', false, ['likho', 'likhun', 'likhe', 'likhen']],
        'bujhao'    => ['explain', 'বুঝাও', false, ['bujhao', 'bujhiye', 'bujhan']],
        'shikhao'   => ['teach', 'শেখাও', false, ['shikhao', 'shekhao', 'shikhan']],
        'hobe'      => ['will be', 'হবে', false, ['hobe', 'hbe', 'hoibo', 'hobo']],
        'hoy'       => ['is/happens', 'হয়', false, ['hoy', 'hoi', 'hoyechhe', 'hoyeche', 'hoise']],
        'kor'       => ['do', 'করো', false, ['kori', 'korbo', 'koro', 'korun', 'korte', 'kore', 'korechi', 'korlam']],
        'pari'      => ['can', 'পারি', false, ['pari', 'parbo', 'parben', 'parle', 'paro', 'parchi']],
        'chai'      => ['want', 'চাই', false, ['chai', 'chaii', 'chaichi', 'chacchi']],
        'lagbe'     => ['need', 'লাগবে', false, ['lagbe', 'lage', 'dorkar', 'dorkari']],
        'ache'      => ['is/exists', 'আছে', false, ['ache', 'achhe', 'ase', 'achi']],
        'nai'       => ['does not exist', 'নেই', false, ['nai', 'nei', 'nay']],
        'na'        => ['no/not', 'না', false, ['na', 'nah']],
        'valo'      => ['good', 'ভালো', false, ['valo', 'bhalo', 'balo', 'bhaalo']],
        'kharap'    => ['bad', 'খারাপ', false, ['kharap', 'kharaap']],
        'nam'       => ['name', 'নাম', false, ['nam', 'naam']],
        'eta'       => ['this', 'এটা', false, ['eta', 'etar', 'eita']],
        'ota'       => ['that', 'ওটা', false, ['ota', 'oita', 'seta', 'sheta']],
        'ei'        => ['this', 'এই', false, ['ei']],
        'jemon'     => ['like/such as', 'যেমন', false, ['jemon', 'jeman']],
        'jonno'     => ['for', 'জন্য', false, ['jonno', 'jono', 'jonne']],
        'shomporke' => ['about', 'সম্পর্কে', false, ['shomporke', 'somporke', 'sompokhe']],
        'bishoye'   => ['regarding', 'বিষয়ে', false, ['bishoye', 'bishoy', 'bisoye']],
        'ekta'      => ['a/one', 'একটা', false, ['ekta', 'ekti']],
        'ar'        => ['and/more', 'আর', false, ['ar', 'aar', 'aro']],
        'dhonnobad' => ['thanks', 'ধন্যবাদ', false, ['dhonnobad', 'dhannobad', 'dhonyobad']],
        'ajke'      => ['today', 'আজ', false, ['ajke', 'aj', 'ajk', 'aaj']],
        'ekhon'     => ['now', 'এখন', false, ['ekhon', 'akhon', 'ekhn']],
        'jani'      => ['know', 'জানি', false, ['jani', 'janen', 'jante', 'janbo', 'jano']],

        // ---------- বিষয়বস্তু (terms) ----------
        'bangladesh' => ['Bangladesh', 'বাংলাদেশ', true, ['bangladesher', 'bangladeshe', 'bangladeshi', 'bd']],
        'rajdhani'   => ['capital', 'রাজধানী', true, ['rajdhanir', 'rajdhaani', 'rajdani']],
        'dhaka'      => ['Dhaka', 'ঢাকা', true, ['dhakar', 'dhakay', 'dhaaka']],
        'desh'       => ['country', 'দেশ', true, ['desher', 'deshe']],
        'jatiyo'     => ['national', 'জাতীয়', true, ['jatio', 'jatiyo']],
        'potaka'     => ['flag', 'পতাকা', true, ['pataka']],
        'shongit'    => ['anthem', 'সংগীত', true, ['songit', 'sangeet']],
        'bhasha'     => ['language', 'ভাষা', true, ['basha', 'bhashar']],
        'mudra'      => ['currency', 'মুদ্রা', true, ['mudrar', 'taka', 'takar']],
        'itihas'     => ['history', 'ইতিহাস', true, ['itihash', 'itihaser']],
        'khabar'     => ['food', 'খাবার', true, ['khabarer', 'khaddo']],
        'shasthyo'   => ['health', 'স্বাস্থ্য', true, ['sasthya', 'shastho', 'shasthya']],
        'dua'        => ['dua', 'দোয়া', true, ['dowa', 'doa', 'doya']],
        'namaz'      => ['prayer', 'নামাজ', true, ['namaj', 'salat', 'salah']],
        'quran'      => ['Quran', 'কুরআন', true, ['kuran', 'koran', 'kuraan']],
        'khobor'     => ['news', 'খবর', true, ['khabor', 'songbad']],
        'chuti'      => ['holiday', 'ছুটি', true, ['chutir']],
        'porjoton'   => ['tourism', 'পর্যটন', true, ['porjotok']],
        'bazar'      => ['market', 'বাজার', true, ['bajar', 'bazaar']],
        'shiksha'    => ['education', 'শিক্ষা', true, ['shikkha', 'shikkhar']],
        'khela'      => ['sports', 'খেলা', true, ['kheladhula']],
        'abohawa'    => ['weather', 'আবহাওয়া', true, ['abhawa', 'obohawa']],
        'bibhag'     => ['division', 'বিভাগ', true, ['bibhager']],
        'jela'       => ['district', 'জেলা', true, ['jelar']],
        'shadhinota' => ['independence', 'স্বাধীনতা', true, ['shwadhinota', 'shadhin', 'swadhinota', 'shadhinotar']],
        'jor'        => ['fever', 'জ্বর', true, ['jwor']],
    ];

    private static ?array $index = null;

    // =========================================================
    // Language detection
    // =========================================================
    public function hasBengaliScript(string $text): bool
    {
        return (bool) preg_match('/[\x{0980}-\x{09FF}]/u', $text);
    }

    /** @return 'bn'|'banglish'|'en' */
    public function languageMode(string $text): string
    {
        if ($this->hasBengaliScript($text)) {
            return 'bn';
        }

        $score = 0.0;
        foreach ($this->tokens($text) as $token) {
            $key = $this->canonical($token);
            if ($key === null) {
                continue;
            }

            $entry = self::LEXICON[$key];

            // "dhaka", "quran" ইত্যাদি ইংরেজিতেও একই — এগুলো Banglish সিগন্যাল নয়
            if ($entry[2] && $token === mb_strtolower($entry[0])) {
                continue;
            }

            $score += in_array($key, self::WEAK, true) ? 0.5 : 1.0;
        }

        return $score >= 1.0 ? 'banglish' : 'en';
    }

    // =========================================================
    // Tokenizing / canonicalizing
    // =========================================================
    public function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', ' ', $text) ?? $text;

        return preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public function canonical(string $token): ?string
    {
        $index = $this->index();

        $candidates = [
            $token,
            preg_replace('/(.)\1{2,}/u', '$1$1', $token) ?? $token, // kemooon → kemoon
            preg_replace('/(.)\1+/u', '$1', $token) ?? $token,       // kemmon → kemon
        ];

        foreach ($candidates as $candidate) {
            if (isset($index[$candidate])) {
                return $index[$candidate];
            }
        }

        // Banglish বিভক্তি: bangladeshgulo, dhakar, rajdhanite ...
        foreach (['der', 'er', 'ke', 'te', 'ta', 'ti', 'gulo', 'e', 'r'] as $suffix) {
            $len = mb_strlen($suffix);
            if (mb_strlen($token) > $len + 3 && str_ends_with($token, $suffix)) {
                $stem = mb_substr($token, 0, -$len);
                if (isset($index[$stem])) {
                    return $index[$stem];
                }
            }
        }

        return null;
    }

    /** @return string[] */
    public function canonicalTokens(string $text): array
    {
        $keys = [];
        foreach ($this->tokens($text) as $token) {
            $key = $this->canonical($token);
            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    // =========================================================
    // Hints for the small model
    // =========================================================

    /** "bangladesher=Bangladesh; rajdhani=capital; kothay=where" */
    public function hints(string $text): string
    {
        $pairs = [];
        foreach ($this->tokens($text) as $token) {
            $key = $this->canonical($token);
            if ($key === null) {
                continue;
            }
            $pairs[$token] = $token . '=' . self::LEXICON[$key][0];
        }

        return implode('; ', array_values($pairs));
    }

    /** ইংরেজি উত্তরে থাকা মূল শব্দের বাংলা প্রতিশব্দ — অনুবাদ নির্ভুল করতে */
    public function englishGlossary(string $english): string
    {
        $pairs = [];
        foreach (self::LEXICON as $entry) {
            if (! $entry[2]) {
                continue;
            }
            if (preg_match('/\b' . preg_quote($entry[0], '/') . '\b/iu', $english)) {
                $pairs[] = $entry[0] . '=' . $entry[1];
            }
        }

        return implode('; ', $pairs);
    }

    // =========================================================
    // Search keywords (Banglish → বাংলা)
    // =========================================================

    /** @return string[] */
    public function searchKeywords(string $text): array
    {
        $out = [];

        foreach ($this->tokens($text) as $token) {
            if ($this->hasBengaliScript($token)) {
                if (mb_strlen($token) >= 2 && ! in_array($token, self::BN_STOP, true)) {
                    $out[] = $token;
                }
                continue;
            }

            $key = $this->canonical($token);
            if ($key !== null) {
                if (self::LEXICON[$key][2]) {
                    $out[] = self::LEXICON[$key][1];
                }
                continue;
            }

            if (mb_strlen($token) >= 3 && ! in_array($token, self::EN_STOP, true)) {
                $out[] = $token;
            }
        }

        return array_values(array_unique(array_slice($out, 0, 8)));
    }

    // =========================================================
    // Internals
    // =========================================================
    private function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $index = [];
        foreach (self::LEXICON as $key => $entry) {
            $index[$key] = $key;
            foreach ($entry[3] as $variant) {
                $index[$variant] = $key;
            }
        }

        return self::$index = $index;
    }
}
