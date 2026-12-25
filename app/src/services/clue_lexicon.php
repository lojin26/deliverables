<?php
/**
 * Ownership-evidence lexicon — DATA ONLY.
 *
 * This is the vocabulary ClueMatcher uses when it compares a claimant's answer with the
 * finder's private clue (FR-11, FR-12). It is deliberately NOT the public search
 * dictionary in src/search/dictionary.php, and it must never be replaced by it:
 *
 *   - The search dictionary is PERMISSIVE on purpose. It files "pro", "max", "plus" and
 *     "ultra" under one concept and "navy" under "blue" together with every other shade,
 *     because a search that returns a few extra reports costs nothing.
 *   - Proving ownership is the opposite job. "iPhone 15 Pro" and "iPhone 15 Plus" are two
 *     different phones, "128 GB" is not "256 GB", and the initials "NG" are not "NC". So
 *     here every model variant is its own concept, colours and materials belong to
 *     attributes whose values can CONTRADICT each other, and numbers, codes, sizes and
 *     initials are never in this file at all — they are compared exactly, character for
 *     character, by the matcher.
 *
 * HOW TO EXTEND IT
 * ----------------
 * Add a row to 'concepts':   'id' => ['class', 'term|term|مصطلح|multi word term']
 *
 *   - One concept is one idea, with every spelling a student might type for it in English
 *     and Arabic. Putting both languages in the SAME row is the whole mechanism that lets
 *     an Arabic answer match an English clue and the other way round.
 *   - Write terms naturally. They are normalised when the file is loaded, so hamza,
 *     diacritics, ة/ه, ى/ي and capital letters need no thought.
 *   - A term may contain spaces; longer phrases are matched before single words.
 *   - A term may appear in ONE concept only, and may not also be a stop word, a negator,
 *     a unit or a cue. tests/test_regressions.php (R14i) checks this through
 *     ClueMatcher::lexiconProblems(), so a mistake here fails the suite instead of
 *     silently changing who can claim what.
 *   - The class decides how much a matched detail is worth and whether two different
 *     values of it contradict each other. See 'classes' below.
 *
 * WHAT THIS IS NOT
 * ----------------
 * A translation service. A word that is in neither language's list is still compared —
 * literally and with bounded typo tolerance — but only against the same word in the same
 * script. Nothing here calls a network, a model or any external service.
 */
declare(strict_types=1);

return [

    /*
     * class => [evidence weight, weight when unsupported, attribute group]
     *
     * Evidence weight: what a matched PRIVATE detail of this class contributes. Distinctive
     * details (a motif, a mark, a colour, a number) outweigh generic category words (the
     * item noun, "small", "left"), so "blue dolphin" proves more than "leather keychain".
     *
     * Unsupported weight: what the same kind of detail costs when the answer states it and
     * the clue does not. Descriptive vocabulary is charged in full — a list of plausible
     * guesses is made of exactly these words — while filler-like classes cost little.
     *
     * Attribute group: two DIFFERENT values in one group contradict each other.
     *   variant, size: any value the clue does not record is a contradiction — an item
     *     has one model variant and one size.
     *   brand, family: a thing has one maker and one model, so another one for the SAME
     *     thing is a contradiction ("Gucci wallet" for a Lacoste wallet). A maker named
     *     for another thing ("my Visa card" inside it, a charger "for my Samsung") is an
     *     extra detail; two or more of those are a list.
     *   multi groups (color, material, topic, side, depth, height): an item may have
     *     several, so a value is a contradiction only when it REPLACES the recorded ones —
     *     on the item as a whole, or on the one part it is attached to ("black strap" for
     *     a brown strap) — or when two or more foreign values are listed.
     */
    'classes' => [
        'color'    => [2.0, 2.0, 'color'],
        'material' => [1.5, 1.5, 'material'],
        'design'   => [2.5, 2.5, null],
        'mark'     => [2.0, 2.0, null],
        'shape'    => [1.5, 1.5, null],
        'brand'    => [1.0, 1.0, 'brand'],
        'family'   => [1.0, 1.0, 'family'],
        'variant'  => [1.0, 1.0, 'variant'],
        'size'     => [1.5, 1.5, 'size'],
        'detail'   => [1.0, 1.0, null],
        'part'     => [1.0, 1.0, null],
        'item'     => [1.0, 1.0, null],
        'topic'    => [1.5, 1.5, 'topic'],
        'place'    => [0.5, 0.25, null],
        'position' => [0.5, 0.25, null],
        'adj'      => [0.5, 0.25, null],
    ],

    /* Classes whose terms a misspelled word may be corrected to on its own (one edit,
     * same first letter). Everything else is typo-matched only pairwise, against the
     * actual words of the other text. */
    'fuzzy_classes' => ['color', 'material', 'brand', 'family', 'variant'],

    'concepts' => [

        // ------------------------------------------------------------ colours
        'color.red'    => ['color', 'red|reddish|maroon|burgundy|crimson|scarlet|wine red|أحمر|حمراء|حمرا|حمرة|حمر|عنابي|عنابية|خمري|خمرية|نبيتي'],
        'color.blue'   => ['color', 'blue|bluish|navy|navy blue|azure|sky blue|baby blue|royal blue|dark blue|light blue|أزرق|زرقاء|زرقا|زرقة|زرق|كحلي|كحلية|سماوي|سماوية|لبني|نيلي'],
        'color.green'  => ['color', 'green|greenish|olive|mint|lime|dark green|light green|أخضر|خضراء|خضرا|خضرة|زيتي|زيتية|زيتوني|فستقي|عشبي'],
        'color.teal'   => ['color', 'teal|turquoise|cyan|aqua|تركواز|تركوازي|فيروزي|فيروزية|تيفاني'],
        'color.black'  => ['color', 'black|jet black|أسود|سوداء|سودا|سودة|سود'],
        'color.white'  => ['color', 'white|أبيض|بيضاء|بيضا|بيضة|بيض'],
        'color.grey'   => ['color', 'grey|gray|greyish|grayish|charcoal|graphite|space grey|space gray|dark grey|dark gray|light grey|light gray|رمادي|رمادية|رصاصي|رصاصية|سكني|سكنية|فحمي'],
        'color.silver' => ['color', 'silver|silvery|فضي|فضية|فضة|سلفر'],
        'color.gold'   => ['color', 'gold|golden|ذهبي|ذهبية|دهبي|ذهب|جولد|قولد'],
        'color.bronze' => ['color', 'bronze|copper|برونزي|برونزية|نحاسي|نحاسية'],
        'color.rosegold' => ['color', 'rose gold|rosegold|روز جولد|روز قولد|ذهبي وردي'],
        'color.brown'  => ['color', 'brown|brownish|tan|camel|بني|بنية|جملي|عسلي|عسلية|شوكولاتي|قهوائي'],
        'color.beige'  => ['color', 'beige|cream|creamy|ivory|khaki|nude|off white|offwhite|بيج|كريمي|كريمية|سكري|سكرية|عاجي|خاكي|اوف وايت'],
        'color.yellow' => ['color', 'yellow|yellowish|mustard|أصفر|صفراء|صفرا|صفرة|خردلي|ليموني'],
        'color.orange' => ['color', 'orange|برتقالي|برتقالية|أورنج'],
        'color.pink'   => ['color', 'pink|pinkish|fuchsia|magenta|hot pink|وردي|وردية|زهري|زهرية|بينك|فوشيا|فوشي'],
        'color.purple' => ['color', 'purple|violet|lilac|lavender|mauve|بنفسجي|بنفسجية|بنفسج|موف|ليلكي|أرجواني'],
        'color.transparent' => ['color', 'transparent|clear|translucent|see through|شفاف|شفافة'],

        // ---------------------------------------------------------- materials
        'mat.leather' => ['material', 'leather|leatherette|faux leather|جلد|جلدي|جلدية|جلود'],
        'mat.plastic' => ['material', 'plastic|بلاستيك|بلاستيكي|بلاستيكية|بلاستك'],
        'mat.metal'   => ['material', 'metal|metallic|steel|stainless|stainless steel|aluminium|aluminum|iron|alloy|معدن|معدني|معدنية|حديد|حديدي|ستانلس|ستيل|ألمنيوم|الومنيوم'],
        'mat.fabric'  => ['material', 'fabric|cloth|textile|canvas|قماش|قماشي|قماشية|كانفاس|خيش'],
        'mat.rubber'  => ['material', 'rubber|silicone|silicon|مطاط|مطاطي|مطاطية|سيليكون|سيلكون|سليكون|ربل'],
        'mat.wood'    => ['material', 'wood|wooden|خشب|خشبي|خشبية'],
        'mat.glass'   => ['material', 'glass|زجاج|زجاجي|زجاجية|قزاز'],
        'mat.paper'   => ['material', 'paper|cardboard|carton|ورق|ورقي|ورقية|كرتون'],
        'mat.cotton'  => ['material', 'cotton|قطن|قطني|قطنية'],
        'mat.wool'    => ['material', 'wool|woolen|woollen|knitted|knit|صوف|صوفي|صوفية|تريكو'],
        'mat.denim'   => ['material', 'denim|دنم'],
        'mat.nylon'   => ['material', 'nylon|polyester|نايلون|بوليستر'],
        'mat.velvet'  => ['material', 'velvet|suede|مخمل|مخملي|قطيفة|شمواه'],
        'mat.ceramic' => ['material', 'ceramic|porcelain|سيراميك|فخار|خزف'],
        'mat.fur'     => ['material', 'fur|furry|fluffy|فرو|فروي'],

        // ------------------------------------------- motifs, figures, designs
        'design.dolphin'   => ['design', 'dolphin|dolphins|دلفين|دولفين|دلافين'],
        'design.star'      => ['design', 'star|stars|نجمة|نجوم|نجمات'],
        'design.heart'     => ['design', 'heart|hearts|قلب|قلوب'],
        'design.flower'    => ['design', 'flower|flowers|rose|roses|وردة|ورود|وردات|زهرة|زهور|أزهار'],
        'design.butterfly' => ['design', 'butterfly|butterflies|فراشة|فراشات'],
        'design.cat'       => ['design', 'cat|cats|kitten|kitty|قطة|قط|قطط|بسة|هرة'],
        'design.dog'       => ['design', 'dog|dogs|puppy|كلب|كلاب|جرو'],
        'design.bird'      => ['design', 'bird|birds|طير|طيور|عصفور|عصافير|طائر|حمامة'],
        'design.bear'      => ['design', 'bear|teddy|teddy bear|دب|دبدوب|دبة'],
        'design.panda'     => ['design', 'panda|باندا'],
        'design.rabbit'    => ['design', 'rabbit|bunny|أرنب|أرانب'],
        'design.fish'      => ['design', 'fish|سمكة|سمك|أسماك'],
        'design.horse'     => ['design', 'horse|حصان|خيل|فرس'],
        'design.lion'      => ['design', 'lion|أسد'],
        'design.tiger'     => ['design', 'tiger|نمر'],
        'design.eagle'     => ['design', 'eagle|falcon|hawk|نسر|صقر'],
        'design.owl'       => ['design', 'owl|بومة'],
        'design.turtle'    => ['design', 'turtle|tortoise|سلحفاة|سلحفة'],
        'design.elephant'  => ['design', 'elephant|فيل'],
        'design.unicorn'   => ['design', 'unicorn|يونيكورن|وحيد القرن'],
        'design.dragon'    => ['design', 'dragon|تنين'],
        'design.dinosaur'  => ['design', 'dinosaur|dino|ديناصور'],
        'design.moon'      => ['design', 'moon|crescent|قمر|هلال'],
        'design.sun'       => ['design', 'sun|sunshine|شمس'],
        'design.cloud'     => ['design', 'cloud|clouds|غيمة|غيوم|سحابة'],
        'design.tree'      => ['design', 'tree|trees|palm|شجرة|شجر|نخلة'],
        'design.leaf'      => ['design', 'leaf|leaves|clover|ورقة شجر|برسيم'],
        'design.mountain'  => ['design', 'mountain|mountains|جبل|جبال'],
        'design.crown'     => ['design', 'crown|تاج'],
        'design.skull'     => ['design', 'skull|جمجمة'],
        'design.cross'     => ['design', 'cross|صليب'],
        'design.eye'       => ['design', 'eye|eyes|evil eye|عين|عيون'],
        'design.hand'      => ['design', 'hamsa|كف|خمسة وخميسة'],
        'design.flag'      => ['design', 'flag|flags|علم|أعلام'],
        'design.map'       => ['design', 'map|خريطة|خارطة'],
        'design.anchor'    => ['design', 'anchor|مرساة|هلب'],
                'design.ball'      => ['design', 'ball|football|soccer|basketball|كرة|كرة قدم|كرة سلة|طابة|فطبول'],
        'design.smiley'    => ['design', 'smiley|smile|emoji|smiling face|laughing face|سمايل|سمايلي|ابتسامة|وجه مبتسم|وجه ضاحك|وجه سمايل|وجه يضحك|وجه بيضحك|ايموجي'],
        'design.rainbow'   => ['design', 'rainbow|قوس قزح'],
        'design.diamond'   => ['design', 'diamond|diamonds|ألماس|ماسة|الماسة'],
        'design.pearl'     => ['design', 'pearl|pearls|لؤلؤ|لولو'],
        'design.stone'     => ['design', 'stone|stones|gem|gemstone|crystal|حجر|أحجار|فص|فصوص|كريستال'],
        'design.bow'       => ['design', 'bow|bowtie|فيونكة|بابيون'],
        'design.feather'   => ['design', 'feather|feathers|ريشة|ريش'],
        'design.wing'      => ['design', 'wing|wings|جناح|أجنحة'],
        'design.house'     => ['design', 'house|منزل|دار'],
        'design.tower'     => ['design', 'tower|eiffel|برج|ايفل'],
        'design.plane'     => ['design', 'plane|airplane|aeroplane|طائرة|طيارة'],
        'design.ship'      => ['design', 'ship|boat|سفينة|قارب'],
        'design.bicycle'   => ['design', 'bicycle|bike|دراجة|بسكليت'],
        'design.guitar'    => ['design', 'guitar|music note|جيتار|غيتار|نوتة موسيقية'],
        'design.robot'     => ['design', 'robot|روبوت'],
        'design.cherry'    => ['design', 'cherry|cherries|كرز'],
        'design.strawberry' => ['design', 'strawberry|فراولة'],
        'design.banana'    => ['design', 'banana|موز|موزة'],
        'design.pineapple' => ['design', 'pineapple|أناناس'],
        'design.watermelon' => ['design', 'watermelon|بطيخ|بطيخة'],
        'design.snowflake' => ['design', 'snowflake|snow|ثلج|ندفة ثلج'],
        'design.fire'      => ['design', 'fire|flame|flames|نار|لهب'],
        'design.lightning' => ['design', 'lightning|bolt|برق|صاعقة'],
        'design.peace'     => ['design', 'peace|peace sign|علامة السلام'],
        'design.infinity'  => ['design', 'infinity|لانهاية|انفينيتي'],
        'design.arrow'     => ['design', 'arrow|arrows|سهم|أسهم'],
        'design.compass'   => ['design', 'compass|بوصلة'],
        'design.allah'     => ['design', 'allah|الله|لفظ الجلالة'],
        'design.kursi'     => ['design', 'ayat al kursi|آية الكرسي'],
        'design.mashallah' => ['design', 'mashallah|masha allah|ما شاء الله'],
        'design.palestine' => ['design', 'palestine|فلسطين'],
        'design.jordan'    => ['design', 'jordan|الأردن'],
        'design.kitty'     => ['design', 'hello kitty|هيلو كيتي'],
        'design.mickey'    => ['design', 'mickey|minnie|mickey mouse|ميكي|ميكي ماوس|ميني ماوس'],
        'design.spiderman' => ['design', 'spiderman|spider man|سبايدرمان|سبايدر مان'],
        'design.batman'    => ['design', 'batman|باتمان'],
        'design.superman'  => ['design', 'superman|سوبرمان'],
        'design.pikachu'   => ['design', 'pikachu|pokemon|بيكاتشو|بوكيمون'],
        'design.minion'    => ['design', 'minion|minions|مينيون'],
        'design.spongebob' => ['design', 'spongebob|sponge bob|سبونج بوب'],
        'design.stitch'    => ['design', 'stitch|ستيتش'],
        'design.barbie'    => ['design', 'barbie|باربي'],
        'design.anime'     => ['design', 'anime|cartoon|انمي|كرتوني|شخصية كرتونية'],

        // -------------------------------------------- marks, damage, writing
        'mark.scratch'   => ['mark', 'scratch|scratches|scratched|scuff|scuffs|scuffed|scrape|scraped|خدش|خدوش|مخدوش|مخدوشة|خدشة|خربشة|خرابيش|مخربش|مخربشة'],
        'mark.crack'     => ['mark', 'crack|cracks|cracked|broken|broke|shattered|smashed|chipped|chip|كسر|كسور|مكسور|مكسورة|مكسر|مكسرة|شرخ|شروخ|مشروخ|مشروخة|مشعور|مشعورة'],
        'mark.damage'    => ['mark', 'damage|damaged|defect|defective|faulty|تالف|تالفة|متضرر|خربان|خربانة|معطوب|عطل|ضرر', 1.0],
        'mark.sticker'   => ['mark', 'sticker|stickers|decal|ستيكر|ستيكرات|ستكر|ستكرات|استيكر|ملصق|ملصقات|لاصق|لاصقة|لصقة|لزقة'],
        'mark.stain'     => ['mark', 'stain|stains|stained|blot|smudge|spot|spots|بقعة|بقع|مبقع|مبقعة|لطخة|لطخات|ملطخ'],
        'mark.dent'      => ['mark', 'dent|dents|dented|طعجة|مطعوج|مطعوجة|بعجة|مبعوج|مبعوجة|خبطة'],
        'mark.tear'      => ['mark', 'tear|torn|ripped|rip|مشقوق|مشقوقة|ممزق|ممزقة|مزق|تمزق|مشلوخ|شق|مفتوق|مقطوع|مقطوعة'],
        'mark.hole'      => ['mark', 'hole|holes|pierced|ثقب|ثقوب|خرم|خروم|مخروم|مثقوب|مخزوق'],
        'mark.burn'      => ['mark', 'burn|burnt|burned|حرق|حروق|محروق|محروقة'],
        'mark.engraving' => ['mark', 'engraved|engraving|engrave|inscribed|inscription|etched|carved|embossed|محفور|محفورة|حفر|نقش|منقوش|منقوشة|نقشة'],
        'mark.written'   => ['mark', 'written|writing|handwritten|handwriting|wrote|مكتوب|مكتوبة|كتابة|مخطوط', 0.75],
        'mark.drawing'   => ['mark', 'drawing|drawn|doodle|doodles|sketch|رسمة|رسم|مرسوم|مرسومة|رسومات|رسوم', 1.5],
        'mark.print'     => ['mark', 'printed|print|مطبوع|مطبوعة|طباعة', 1.0],
        'mark.faded'     => ['mark', 'faded|fading|worn|worn out|dog eared|dog ears|باهت|باهتة|مهترئ|بالي|مستهلك', 1.5],
        'mark.bent'      => ['mark', 'bent|bend|crooked|warped|twisted|معوج|معوجة|مثني|مثنية|ملوي|ملتوي|أعوج|مايل|مايلة'],
        'mark.missing'   => ['mark', 'missing|ناقص|ناقصة', 1.5],
        'mark.loose'     => ['mark', 'loose|wobbly|مرخي|مرخية|فالت|مخلوع|مخلوعة', 1.5],
        'mark.tape'      => ['mark', 'tape|taped|شريط لاصق|تيب', 1.5],
        'mark.rust'      => ['mark', 'rust|rusty|rusted|صدأ|مصدي|مصدية|مصدئ'],
        'mark.chewed'    => ['mark', 'chewed|bitten|bite|bites|gnawed|bite marks|معضوض|معضوضة|عضة|ممضوغ'],
        'mark.glue'      => ['mark', 'glue|glued|صمغ|غراء|ملزق|مصمغ', 1.5],
        'mark.knot'      => ['mark', 'knot|knotted|tied|عقدة|معقود|مربوط|مربوطة', 1.5],
        'mark.signature' => ['mark', 'signature|signed|autograph|توقيع|إمضاء'],
        'mark.patch'     => ['mark', 'patch|patched|رقعة|مرقع'],
        'mark.paint'     => ['mark', 'paint|painted|دهان|مدهون|طلاء|مصبوغ', 1.5],

        // ------------------------------------- what a mark says or consists of
        'detail.initials' => ['detail', 'initials|initial|monogram|letters|letter|الأحرف|أحرف|حروف|حرف|حرفين'],
        'detail.name'     => ['detail', 'name|names|named|اسم|اسمي|اسمه|اسمها|أسماء', 1.5],
        'detail.logo'     => ['detail', 'logo|logos|emblem|badge|شعار|شعارات|لوجو|لوغو'],
        'detail.text'     => ['detail', 'text|word|words|phrase|quote|slogan|نص|كلمة|كلمات|جملة'],
        'detail.date'     => ['detail', 'date|dated|تاريخ'],
        'detail.photo'    => ['detail', 'photo|photos|picture|pictures|image|pic|صورة|صور'],
        'detail.wallpaper' => ['detail', 'wallpaper|lockscreen|lock screen|background|خلفية|خلفية الشاشة'],
        'detail.note'     => ['detail', 'note|notes|نوت|ملاحظة|ملاحظات'],
        'detail.membership' => ['detail', 'membership|subscription|اشتراك|اشتراكات|عضوية'],
        'detail.mark'     => ['detail', 'mark|marks|marking|markings|sign|علامة|علامات|إشارة', 0.5],
        'detail.pattern'  => ['detail', 'pattern|design|نقشات|تصميم|رسمة مميزة', 0.5],
        'detail.window'   => ['detail', 'window|شباك|نافذة'],
        'detail.coffee'   => ['detail', 'coffee|nescafe|قهوة|نسكافيه'],
        'detail.tea'      => ['detail', 'tea|شاي'],
        'detail.ink'      => ['detail', 'ink|حبر'],
        'detail.oil'      => ['detail', 'oil|grease|زيت|شحم'],
        'detail.water'    => ['detail', 'water|wet|مية|موية|مبلول|مبلولة'],
        'detail.mud'      => ['detail', 'mud|dirt|dirty|dust|dusty|طين|وسخ|وسخة|غبار|تراب'],
        'detail.juice'    => ['detail', 'juice|عصير'],
        'detail.chocolate' => ['detail', 'chocolate|شوكولاتة|شوكولا'],
        'detail.bleach'   => ['detail', 'bleach|bleached|كلور|مبيض'],
        'detail.edition'  => ['detail', 'edition|editions|طبعة|اصدار|إصدار|نسخة'],
        'detail.chapter'  => ['detail', 'chapter|chapters|unit|فصل|شابتر'],
        'detail.generation' => ['detail', 'generation|gen|جيل'],
        'detail.series'   => ['detail', 'series|سيريز'],
        'detail.version'  => ['detail', 'version|ver|فيرجن'],
        'detail.volume'   => ['detail', 'volume|vol'],
        'detail.highlight' => ['detail', 'highlighting|highlighted|highlights|underlined|تظليل|مظلل|مظللة|تخطيط|مخطط عليه'],

        // --------------------------------------------------- shapes, patterns
        'shape.round'     => ['shape', 'round|rounded|circular|circle|دائري|دائرية|مدور|مدورة|دائرة'],
        'shape.square'    => ['shape', 'square|squared|مربع|مربعة'],
        'shape.rect'      => ['shape', 'rectangular|rectangle|مستطيل|مستطيلة'],
        'shape.oval'      => ['shape', 'oval|بيضاوي|بيضاوية'],
        'shape.triangle'  => ['shape', 'triangle|triangular|مثلث'],
        'shape.striped'   => ['shape', 'striped|stripes|stripe|مخطط|مخططة|خطوط'],
        'shape.dotted'    => ['shape', 'dotted|dots|polka|منقط|منقطة|نقط|نقاط'],
        'shape.checkered' => ['shape', 'checkered|checked|plaid|tartan|كاروهات|كاروه|مربعات'],
        'shape.floral'    => ['shape', 'floral|مورد|موردة|مشجر|مشجرة'],
        'shape.plain'     => ['shape', 'plain|سادة', 1.0],
        'shape.thin'      => ['shape', 'thin|slim|narrow|رفيع|رفيعة|نحيف|ضيق', 1.0],
        'shape.thick'     => ['shape', 'thick|wide|chunky|سميك|سميكة|عريض|عريضة', 1.0],

        // ------------------------------------------------------------- brands
        'brand.apple'     => ['brand', 'apple|ابل|آبل|أبل|ايبل'],
        'brand.samsung'   => ['brand', 'samsung|سامسونج|سامسونغ|سامسنج'],
        'brand.huawei'    => ['brand', 'huawei|هواوي'],
        'brand.xiaomi'    => ['brand', 'xiaomi|شاومي|شياومي|شيومي'],
        'brand.oppo'      => ['brand', 'oppo|اوبو'],
        'brand.vivo'      => ['brand', 'vivo|فيفو'],
        'brand.realme'    => ['brand', 'realme|ريلمي'],
        'brand.oneplus'   => ['brand', 'oneplus|one plus|ون بلس'],
        'brand.nokia'     => ['brand', 'nokia|نوكيا'],
        'brand.motorola'  => ['brand', 'motorola|موتورولا|موتوريلا'],
        'brand.honor'     => ['brand', 'honor|هونر'],
        'brand.infinix'   => ['brand', 'infinix|انفنكس|انفينكس'],
        'brand.tecno'     => ['brand', 'tecno|تكنو'],
        'brand.google'    => ['brand', 'google|جوجل|قوقل|غوغل'],
        'brand.sony'      => ['brand', 'sony|سوني'],
        'brand.lg'        => ['brand', 'lg|ال جي'],
        'brand.lenovo'    => ['brand', 'lenovo|لينوفو'],
        'brand.hp'        => ['brand', 'hp|hewlett|اتش بي'],
        'brand.dell'      => ['brand', 'dell|ديل'],
        'brand.asus'      => ['brand', 'asus|اسوس'],
        'brand.acer'      => ['brand', 'acer|ايسير'],
        'brand.msi'       => ['brand', 'msi'],
        'brand.toshiba'   => ['brand', 'toshiba|توشيبا'],
        'brand.microsoft' => ['brand', 'microsoft|مايكروسوفت'],
        'brand.amazon'    => ['brand', 'amazon|أمازون'],
        'brand.jbl'       => ['brand', 'jbl|جي بي ال'],
        'brand.beats'     => ['brand', 'beats|بيتس'],
        'brand.bose'      => ['brand', 'bose|بوز'],
        'brand.anker'     => ['brand', 'anker|انكر'],
        'brand.baseus'    => ['brand', 'baseus|بيسوس'],
        // banks, as printed on a card: "Arab Bank" is a name, not the Arabic language
        'brand.arabbank'    => ['brand', 'arab bank|بنك عربي'],
        'brand.housingbank' => ['brand', 'housing bank|بنك اسكان'],
        'brand.cairoamman'  => ['brand', 'cairo amman|cairo amman bank|بنك قاهرة عمان|قاهرة عمان'],
        'brand.islamicbank' => ['brand', 'islamic bank|jordan islamic bank|بنك اسلامي|بنك اسلامي اردني'],
        'brand.etihadbank'  => ['brand', 'etihad bank|bank al etihad|بنك اتحاد'],
        'brand.kuwaitbank'  => ['brand', 'jordan kuwait bank|بنك اردني كويتي'],
        'brand.jordanbank'  => ['brand', 'bank of jordan|بنك اردن'],
        'brand.casio'     => ['brand', 'casio|كاسيو'],
        'brand.fossil'    => ['brand', 'fossil|فوسيل'],
        'brand.rolex'     => ['brand', 'rolex|رولكس'],
        'brand.swatch'    => ['brand', 'swatch|سواتش'],
        'brand.seiko'     => ['brand', 'seiko|سيكو'],
        'brand.citizen'   => ['brand', 'citizen|سيتيزن'],
        'brand.nike'      => ['brand', 'nike|نايك|نايكي'],
        'brand.adidas'    => ['brand', 'adidas|اديداس'],
        'brand.puma'      => ['brand', 'puma|بوما'],
        'brand.reebok'    => ['brand', 'reebok|ريبوك'],
        'brand.newbalance' => ['brand', 'new balance|نيو بالانس'],
        'brand.zara'      => ['brand', 'zara|زارا'],
        'brand.lacoste'   => ['brand', 'lacoste|لاكوست'],
        'brand.gucci'     => ['brand', 'gucci|غوتشي|قوتشي|جوتشي'],
        'brand.lv'        => ['brand', 'louis vuitton|لويس فيتون'],
        'brand.rayban'    => ['brand', 'ray ban|rayban|ريبان|راي بان'],
        'brand.jansport'  => ['brand', 'jansport|جانسبورت'],
        'brand.eastpak'   => ['brand', 'eastpak|ايستباك'],
        'brand.stanley'   => ['brand', 'stanley|ستانلي'],
        'brand.toyota'    => ['brand', 'toyota|تويوتا'],
        'brand.kia'       => ['brand', 'kia|كيا'],
        'brand.hyundai'   => ['brand', 'hyundai|هيونداي|هونداي|هيونداى'],
        'brand.honda'     => ['brand', 'honda|هوندا'],
        'brand.nissan'    => ['brand', 'nissan|نيسان'],
        'brand.mercedes'  => ['brand', 'mercedes|benz|مرسيدس|بنز'],
        'brand.bmw'       => ['brand', 'bmw|بي ام دبليو|بي ام'],
        'brand.ford'      => ['brand', 'ford|فورد'],
        'brand.chevrolet' => ['brand', 'chevrolet|chevy|شيفروليه|شفروليه'],
        'brand.mazda'     => ['brand', 'mazda|مازدا'],
        'brand.mitsubishi' => ['brand', 'mitsubishi|ميتسوبيشي'],
        'brand.vw'        => ['brand', 'volkswagen|vw|فولكس|فولكسفاجن|فولكس فاجن'],
        'brand.audi'      => ['brand', 'audi|اودي'],
        'brand.lexus'     => ['brand', 'lexus|لكزس'],
        'brand.tesla'     => ['brand', 'tesla|تسلا'],
        'brand.suzuki'    => ['brand', 'suzuki|سوزوكي'],
        'brand.renault'   => ['brand', 'renault|رينو'],
        'brand.peugeot'   => ['brand', 'peugeot|بيجو'],
        'brand.visa'      => ['brand', 'visa|فيزا'],
        'brand.mastercard' => ['brand', 'mastercard|master card|ماستركارد|ماستر كارد'],
        'brand.zain'      => ['brand', 'zain|زين'],
        'brand.umniah'    => ['brand', 'umniah|امنية'],
        'brand.orange'    => ['brand', 'orange telecom|اورانج'],
        'brand.sandisk'   => ['brand', 'sandisk|san disk|سانديسك|سان ديسك'],
        'brand.kingston'  => ['brand', 'kingston|كينغستون|كينجستون'],
        'brand.logitech'  => ['brand', 'logitech|لوجيتك|لوجيتيك'],
        'brand.razer'     => ['brand', 'razer|ريزر'],
        'brand.nikon'     => ['brand', 'nikon|نيكون'],
        'brand.canon'     => ['brand', 'canon'],
        'brand.gopro'     => ['brand', 'gopro|go pro|جو برو'],
        'brand.nintendo'  => ['brand', 'nintendo|نينتندو'],
        'brand.garmin'    => ['brand', 'garmin|جارمن|غارمن'],
        'brand.fitbit'    => ['brand', 'fitbit|فيتبيت'],
        'brand.tissot'    => ['brand', 'tissot|تيسو'],
        'brand.pandora'   => ['brand', 'pandora|باندورا'],
        'brand.swarovski' => ['brand', 'swarovski|سواروفسكي'],
        'brand.dior'      => ['brand', 'dior|ديور'],
        'brand.chanel'    => ['brand', 'chanel|شانيل'],
        'brand.versace'   => ['brand', 'versace|فيرساتشي|فرزاتشي'],
        'brand.armani'    => ['brand', 'armani|ارماني'],
        'brand.ck'        => ['brand', 'calvin klein|كالفن كلاين'],
        'brand.tommy'     => ['brand', 'tommy|tommy hilfiger|تومي'],
        'brand.kors'      => ['brand', 'michael kors|مايكل كورس'],
        'brand.skechers'  => ['brand', 'skechers|سكيتشرز|سكتشرز'],
        'brand.converse'  => ['brand', 'converse|كونفرس'],
        'brand.vans'      => ['brand', 'vans|فانز'],
        'brand.underarmour' => ['brand', 'under armour|under armor|اندر ارمور'],
        'brand.northface' => ['brand', 'north face|نورث فيس'],
        'brand.timberland' => ['brand', 'timberland|تمبرلاند'],
        'brand.crocs'     => ['brand', 'crocs|كروكس'],
        'brand.levis'     => ['brand', 'levis|ليفايز'],
        'brand.parker'    => ['brand', 'parker|باركر'],
        'brand.stabilo'   => ['brand', 'stabilo|ستابيلو'],
        'brand.fabercastell' => ['brand', 'faber castell|faber|فابر كاستل|فابر'],
        'brand.texas'     => ['brand', 'texas instruments|texas|تكساس'],
        'brand.starbucks' => ['brand', 'starbucks|ستاربكس'],
        'brand.jeep'      => ['brand', 'jeep'],

        // ---------------------------------- subjects (books, notebooks, folders)
        'topic.calculus'    => ['topic', 'calculus|كالكولس|تفاضل|تفاضل وتكامل'],
        'topic.math'        => ['topic', 'math|maths|mathematics|رياضيات'],
        'topic.algebra'     => ['topic', 'algebra|جبر'],
        'topic.statistics'  => ['topic', 'statistics|stats|إحصاء'],
        'topic.physics'     => ['topic', 'physics|فيزياء'],
        'topic.chemistry'   => ['topic', 'chemistry|كيمياء'],
        'topic.organic'     => ['topic', 'organic|عضوي'],
        'topic.biology'     => ['topic', 'biology|أحياء|بيولوجي|بيولوجيا'],
        'topic.anatomy'     => ['topic', 'anatomy|تشريح'],
        'topic.pharmacy'    => ['topic', 'pharmacy|pharmacology|صيدلة|فارما'],
        'topic.nursing'     => ['topic', 'nursing|تمريض'],
        'topic.programming' => ['topic', 'programming|coding|برمجة'],
        'topic.database'    => ['topic', 'database|databases|قواعد بيانات|قواعد البيانات'],
        'topic.networks'    => ['topic', 'networks|networking|شبكات'],
        'topic.english'     => ['topic', 'english|انجليزي|إنجليزي|انجليزية|انكليزي'],
        'topic.arabic'      => ['topic', 'arabic|عربي|عربية'],
        'topic.accounting'  => ['topic', 'accounting|محاسبة'],
        'topic.economics'   => ['topic', 'economics|اقتصاد'],
        'topic.management'  => ['topic', 'management|إدارة'],
        'topic.marketing'   => ['topic', 'marketing|تسويق'],
        'topic.law'         => ['topic', 'law|قانون'],
        'topic.engineering' => ['topic', 'engineering|هندسة'],
        'topic.islamic'     => ['topic', 'islamic|إسلامية|اسلامي'],

        // ------------------------------------- product families (imply a brand)
        'fam.iphone'   => ['family', 'iphone|i phone|ايفون|أيفون|آيفون|ايفن|اي فون|آي فون'],
        'fam.ipad'     => ['family', 'ipad|ايباد|آيباد|اي باد'],
        'fam.macbook'  => ['family', 'macbook|mac book|mac|ماك بوك|ماكبوك|ماك'],
        'fam.airpods'  => ['family', 'airpods|airpod|air pods|ايربودز|ايربود|اير بودز'],
        'fam.galaxy'   => ['family', 'galaxy|جالاكسي|جلاكسي|غالاكسي|قالكسي|جالكسي|كالاكسي'],
        'fam.redmi'    => ['family', 'redmi|ريدمي'],
        'fam.poco'     => ['family', 'poco|بوكو'],
        'fam.pixel'    => ['family', 'pixel|بكسل|بيكسل'],
        'fam.thinkpad' => ['family', 'thinkpad|ثينك باد'],
        'fam.ideapad'  => ['family', 'ideapad|ايديا باد'],
        'fam.inspiron' => ['family', 'inspiron|انسبايرون'],
        'fam.playstation' => ['family', 'playstation|بلايستيشن|بلاي ستيشن'],
        'fam.xbox'     => ['family', 'xbox|اكس بوكس'],
        'fam.kindle'   => ['family', 'kindle|كيندل'],
        'fam.gshock'   => ['family', 'g shock|gshock|جي شوك'],
        'fam.corolla'  => ['family', 'corolla|كورولا'],
        'fam.camry'    => ['family', 'camry|كامري'],
        'fam.elantra'  => ['family', 'elantra|النترا'],
        'fam.sonata'   => ['family', 'sonata|سوناتا'],
        'fam.cerato'   => ['family', 'cerato|سيراتو'],
        'fam.sportage' => ['family', 'sportage|سبورتاج'],
        'fam.airtag'   => ['family', 'airtag|air tag|اير تاغ|ايرتاغ'],
        'fam.matebook' => ['family', 'matebook|ميت بوك'],
        'fam.vivobook' => ['family', 'vivobook|zenbook|فيفوبوك|زين بوك'],
        'fam.legion'   => ['family', 'legion|ليجن'],
        'fam.sauvage'  => ['family', 'sauvage|سوفاج'],

        // ------------------------------------------- model variants (distinct)
        'var.pro'   => ['variant', 'pro|برو'],
        'var.max'   => ['variant', 'max|ماكس'],
        'var.plus'  => ['variant', 'plus|بلس|بلاس'],
        'var.ultra' => ['variant', 'ultra|الترا|ألترا|اولترا'],
        'var.mini'  => ['variant', 'mini|ميني'],
        'var.lite'  => ['variant', 'lite|لايت'],
        'var.air'   => ['variant', 'air|اير|إير'],
        'var.se'    => ['variant', 'se'],
        'var.fe'    => ['variant', 'fe'],
        'var.fold'  => ['variant', 'fold|فولد'],
        'var.flip'  => ['variant', 'flip|فليب'],
        'var.neo'   => ['variant', 'neo|نيو'],

        // -------------------------------------------------- sizes (unambiguous)
        'size.xs'   => ['size', 'xs|extra small|اكس سمول'],
        'size.s'    => ['size', 'سمول'],
        'size.m'    => ['size', 'medium|ميديم|مديم|ميديوم'],
        'size.l'    => ['size', 'لارج'],
        'size.xl'   => ['size', 'xl|extra large|x large|اكس لارج'],
        'size.xxl'  => ['size', 'xxl|2xl|xx large|دبل اكس لارج'],
        'size.xxxl' => ['size', 'xxxl|3xl'],

        // -------------------------------------------------------------- parts
        'part.case'     => ['part', 'case|cases|casing|holster|holder|holders|shell|جراب|حافظة|حاملة|بيت نظارة|بيت النظارة'],
        'part.cover'    => ['part', 'cover|covers|binding|كفر|كفرات|كوفر|غلاف|تجليد|جلادة|مجلد|مجلدة'],
        'part.body'     => ['part', 'body|جسم|هيكل'],
        'part.base'     => ['part', 'base|قاعدة|قعر'],
        'part.lid'      => ['part', 'lid|lids|غطاء|غطا|سدادة|غطاية|طبة'],
        'part.cap'      => ['part', 'cap|caps'],
        'part.strap'    => ['part', 'strap|straps|band|bands|belt|wristband|سير|سيور|حزام|أحزمة|حمالة|حمالات|كتافة'],
        'part.handle'   => ['part', 'handle|handles|grip|مسكة|مقبض|يدة|يد الشنطة'],
        'part.zip'      => ['part', 'zip|zipper|zips|zippers|zipper pull|zip pull|zipper pull tab|zip pull tab|pull tab|pull tabs|zipper tab|zip tab|zipper puller|zip puller|سحاب|سحابات|سوستة'],
        'part.pocket'   => ['part', 'pocket|pockets|جيب|جيوب|جيبة'],
        'part.button'   => ['part', 'button|buttons|زر|أزرار|كبسة|كبسات'],
        'part.screen'   => ['part', 'screen|display|شاشة'],
        'part.protector' => ['part', 'protector|screen protector|tempered glass|حماية|لزقة حماية|سكرينة|اسكرينة|سكرين'],
        'part.corner'   => ['part', 'corner|corners|زاوية|زوايا|كورنر|ركن'],
        'part.edge'     => ['part', 'edge|edges|rim|border|حافة|حواف|طرف|أطراف'],
        'part.frame'    => ['part', 'frame|frames|إطار|فريم|برواز'],
        'part.lens'     => ['part', 'lens|lenses|عدسة|عدسات'],
        'part.arm'      => ['part', 'arm|arms|temple|ذراع|أذرع|يد النظارة'],
        'part.chain'    => ['part', 'chain|chains|سلسلة|سلاسل|جنزير|سنسال|سنسول'],
        'part.keyring'  => ['part', 'keyring|key ring|حلقة|حلقات'],
        'part.tag'      => ['part', 'tag|tags|label|labels|ليبل|تاغ|تكت|بطاقة تعريف'],
        'part.charm'    => ['part', 'charm|charms|pendant|تعليقة|تعاليق|دلاية'],
        'part.bead'     => ['part', 'bead|beads|خرز|خرزة'],
        'part.ribbon'   => ['part', 'ribbon|ribbons|شريط|شريطة|شبر'],
        'part.lace'     => ['part', 'lace|laces|shoelace|shoelaces|رباط|ربطة'],
        'part.sleeve'   => ['part', 'sleeve|sleeves|كم|أكمام|كمام'],
        'part.collar'   => ['part', 'collar|ياقة|قبة'],
        'part.hood'     => ['part', 'hood|كبوشة|قلنسوة'],
        'part.battery'  => ['part', 'battery|بطارية'],
        'part.cable'    => ['part', 'cable|cables|cord|wire|كيبل|كابل|سلك|وصلة', 0.5],
        'part.camera'   => ['part', 'camera|cameras|كاميرا|كاميرات'],
        'part.keyboard' => ['part', 'keyboard|كيبورد|لوحة مفاتيح'],
        'part.wheel'    => ['part', 'wheel|wheels|عجل|عجلات|دولاب'],
        'part.dial'     => ['part', 'dial|مينا'],
        'part.buckle'   => ['part', 'buckle|clasp|clip|lock|مشبك|ابزيم|كلبس|قفل'],
        'part.page'     => ['part', 'page|pages|صفحة|صفحات'],
        'part.tip'      => ['part', 'tip|nib|رأس|سن'],
        'part.hinge'    => ['part', 'hinge|مفصل|مفصلة'],
        'part.port'     => ['part', 'port|منفذ|usb c|type c|تايب سي'],
        'part.pin'      => ['part', 'brooch|دبوس|بروش'],
        'part.string'   => ['part', 'string|thread|rope|خيط|حبل'],
        'part.box'      => ['part', 'box|boxes|علبة|صندوق|كرتونة', 0.5],
        'part.bookmark' => ['part', 'bookmark|bookmarks|فاصل|فاصلة|فاصل كتب|فاصل كتاب|بوكمارك'],
        'part.shelf'    => ['part', 'shelf|رف', 0.5],
        'part.lining'   => ['part', 'lining|lined|بطانة|مبطن|مبطنة'],
        'part.pad'      => ['part', 'pad|pads|nose pad|nose pads|وسادة|وسادة الأنف'],

        // -------------------------------------------- item nouns (generic words)
        'item.phone'      => ['item', 'phone|phones|mobile|cellphone|smartphone|cell|هاتف|موبايل|جوال|تلفون|تليفون|خلوي|محمول'],
        'item.laptop'     => ['item', 'laptop|laptops|computer|pc|لابتوب|لاب توب|حاسوب|كمبيوتر|كومبيوتر'],
        'item.tablet'     => ['item', 'tablet|tab|تابلت|لوحي|تاب'],
        'item.watch'      => ['item', 'watch|watches|wristwatch|smartwatch|ساعة|ساعة يد|ساعات'],
        'item.earphones'  => ['item', 'earphones|earphone|earbuds|earbud|buds|headphones|headphone|headset|سماعة|سماعات|هيدفون|بودز'],
        'item.charger'    => ['item', 'charger|chargers|adapter|adaptor|شاحن|شواحن|تشارجر'],
        'item.powerbank'  => ['item', 'powerbank|power bank|باور بانك|باوربانك|بطارية متنقلة|شاحن متنقل'],
        'item.usb'        => ['item', 'usb|flash|flashdrive|flash drive|pendrive|thumbdrive|فلاشة|فلاش|يو اس بي'],
        'item.harddisk'   => ['item', 'hard disk|harddisk|hard drive|هارد|هارد ديسك'],
        'item.calculator' => ['item', 'calculator|آلة حاسبة|حاسبة|كالكوليتر'],
        'item.mouse'      => ['item', 'mouse|ماوس|فأرة'],
        'item.speaker'    => ['item', 'speaker|speakers|سبيكر|مكبر صوت'],
        'item.remote'     => ['item', 'fob|remote|ريموت|كنترول'],
        'item.card'       => ['item', 'card|cards|بطاقة|بطاقات|كرت|كارت|كروت'],
        'item.id'         => ['item', 'id|identity|هوية|هويات'],
        'item.license'    => ['item', 'license|licence|رخصة'],
        'item.passport'   => ['item', 'passport|جواز|جواز سفر|باسبور'],
        'item.wallet'     => ['item', 'wallet|purse|محفظة|محافظ|جزدان'],
        'item.bag'        => ['item', 'bag|bags|pouch|sack|شنطة|شنتة|شنط|حقيبة|حقائب|كيس|أكياس'],
        'item.backpack'   => ['item', 'backpack|rucksack|schoolbag|حقيبة ظهر|شنطة ظهر|شنتة ظهر|باك باك'],
        'item.handbag'    => ['item', 'handbag|tote|clutch|شنطة يد|حقيبة يد|توت'],
        'item.suitcase'   => ['item', 'suitcase|luggage|شنطة سفر|حقيبة سفر'],
        'item.pencilcase' => ['item', 'pencil case|pencilcase|مقلمة'],
        'item.keys'       => ['item', 'key|keys|مفتاح|مفاتيح|مفتاحين'],
        'item.keychain'   => ['item', 'keychain|key chain|keychains|ميدالية|مدالية|ميدالية مفاتيح|مدالية مفاتيح|علاقة مفاتيح|علاقة|تعليقة مفاتيح|حمالة مفاتيح'],
        'item.book'       => ['item', 'book|books|textbook|novel|كتاب|كتب|رواية'],
        'item.notebook'   => ['item', 'notebook|notebooks|notepad|copybook|journal|diary|planner|دفتر|دفاتر|أجندة|مفكرة'],
        'item.folder'     => ['item', 'folder|file|binder|ring binder|ملف|ملفات|فايل|مصنف'],
        'item.paper'      => ['item', 'papers|document|documents|certificate|sheet|sheets|أوراق|وثيقة|وثائق|مستند|شهادة|ورقة'],
        'item.pen'        => ['item', 'pen|pens|pencil|pencils|marker|highlighter|قلم|أقلام|قلم رصاص|قلم تخطيط|قلم حبر|ماركر|هايلايتر'],
        'item.stylus'     => ['item', 'stylus|ستايلس|قلم لمس|قلم الكتروني'],
        'item.bottle'     => ['item', 'bottle|bottles|water bottle|flask|thermos|tumbler|مطرة|قارورة|زجاجة|قنينة|زمزمية|ترمس|زجاجة مي|قنينة مي'],
        'item.mug'        => ['item', 'mug|cup|كوب|كاسة|فنجان|مج'],
        'item.lunchbox'   => ['item', 'lunchbox|lunch box|علبة طعام|لنش بوكس'],
        'item.umbrella'   => ['item', 'umbrella|مظلة|شمسية'],
        'item.glasses'    => ['item', 'glasses|eyeglasses|spectacles|sunglasses|sun glasses|prescription glasses|reading glasses|نظارة|نظارات|نظارة شمسية|نظارة طبية|نظارة قراءة'],
        'item.ring'       => ['item', 'ring|rings|خاتم|خواتم|محبس|دبلة'],
        'item.bracelet'   => ['item', 'bracelet|bracelets|bangle|اسوارة|إسوارة|سوار|أساور|اسورة|انسيال'],
        'item.necklace'   => ['item', 'necklace|قلادة|عقد|طوق'],
        'item.earring'    => ['item', 'earring|earrings|حلق|حلقان|قرط|أقراط'],
        'item.scarf'      => ['item', 'scarf|shawl|hijab|veil|شال|وشاح|حجاب|ايشارب|اشارب|شماغ|حطة|كوفية'],
        'item.hat'        => ['item', 'hat|hats|beanie|baseball cap|snapback|طاقية|قبعة|برنيطة|كاب|كابات'],
        'item.hoodie'     => ['item', 'hoodie|hoody|sweatshirt|هودي|هودية|سويت شيرت'],
        'item.jacket'     => ['item', 'jacket|coat|blazer|lab coat|جاكيت|جاكت|معطف|سترة|كوت|بالطو|مريول'],
        'item.shirt'      => ['item', 'shirt|tshirt|t shirt|blouse|قميص|بلوزة|تيشيرت|تي شيرت'],
        'item.sweater'    => ['item', 'sweater|pullover|jumper|cardigan|بلوفر|كنزة|جرزة'],
        'item.pants'      => ['item', 'pants|trousers|jeans|shorts|بنطلون|بنطال|جينز|شورت'],
        'item.shoes'      => ['item', 'shoe|shoes|sneakers|sneaker|boot|boots|sandals|slippers|حذاء|أحذية|بوط|جزمة|كندرة|شبشب|صندل|سنيكرز|حذاء رياضي'],
        'item.socks'      => ['item', 'sock|socks|جوارب|جرابات|كلسات'],
        'item.opener'     => ['item', 'opener|bottle opener|can opener|فتاحة|فتاحة علب|فتاحة زجاجات'],
        'item.tissues'    => ['item', 'tissue|tissues|napkin|napkins|محارم|مناديل|فاين'],
        'item.ticket'     => ['item', 'ticket|tickets|receipt|تذكرة|تذاكر|وصل|فاتورة'],
        'item.gloves'     => ['item', 'glove|gloves|قفاز|قفازات|كفوف'],
        'item.perfume'    => ['item', 'perfume|cologne|fragrance|عطر|عطور|بارفان'],
        'item.medicine'   => ['item', 'medicine|medication|pills|inhaler|دواء|أدوية|حبوب|بخاخ'],
        'item.toy'        => ['item', 'toy|doll|plush|لعبة|دمية|ألعاب'],
        'item.helmet'     => ['item', 'helmet|خوذة'],
        'item.money'      => ['item', 'money|cash|coins|نقود|مصاري|فلوس|كاش'],
        'item.car'        => ['item', 'car|cars|vehicle|سيارة|سيارات', 1.0],
        'item.lighter'    => ['item', 'lighter|ولاعة|قداحة'],
        'item.mirror'     => ['item', 'mirror|مراية|مرآة'],
        'item.brush'      => ['item', 'brush|comb|فرشاة|مشط'],
        'item.makeup'     => ['item', 'makeup|lipstick|مكياج|روج|أحمر شفاه'],
        'item.ruler'      => ['item', 'ruler|مسطرة'],
        'item.scissors'   => ['item', 'scissors|مقص'],
        'item.eraser'     => ['item', 'eraser|sharpener|ممحاة|محاية|براية'],
        'item.sim'        => ['item', 'sim|sim card|سيم|شريحة'],
        'item.memory'     => ['item', 'memory card|sd card|كرت ميموري|ذاكرة|ميموري'],
        'item.towel'      => ['item', 'towel|منشفة|بشكير'],
        'item.rosary'     => ['item', 'rosary|misbaha|prayer beads|مسبحة|سبحة'],
        'item.quran'      => ['item', 'quran|مصحف|قرآن'],
        'item.bank'       => ['item', 'bank|بنك|مصرف'],

        // ---------------------------------- places (public by nature, low value)
        'place.library'   => ['place', 'library|مكتبة'],
        'place.cafeteria' => ['place', 'cafeteria|canteen|restaurant|cafe|كافتيريا|كافيتيريا|مطعم|كافيه'],
        'place.gate'      => ['place', 'gate|entrance|بوابة|مدخل'],
        'place.building'  => ['place', 'building|block|مبنى|بناية|عمارة|بلوك'],
        'place.floor'     => ['place', 'floor|level|طابق|دور'],
        'place.room'      => ['place', 'room|hall|classroom|class|lecture|غرفة|قاعة|صف|محاضرة|مدرج'],
        'place.lab'       => ['place', 'lab|laboratory|مختبر|معمل'],
        'place.parking'   => ['place', 'parking|garage|موقف|مواقف|كراج'],
        'place.bus'       => ['place', 'bus|buses|باص|باصات|حافلة'],
        'place.mosque'    => ['place', 'mosque|prayer room|مسجد|مصلى'],
        'place.gym'       => ['place', 'gym|جيم|نادي|صالة|نادي رياضي|صالة رياضية|صالة رياضة'],
        'place.stairs'    => ['place', 'stairs|stair|staircase|درج|سلم'],
        'place.corridor'  => ['place', 'corridor|hallway|ممر|كوريدور'],
        'place.bathroom'  => ['place', 'bathroom|toilet|restroom|wc|حمام|حمامات'],
        'place.table'     => ['place', 'table|desk|office|طاولة|مكتب'],
        'place.chair'     => ['place', 'chair|seat|bench|كرسي|كراسي|مقعد'],
        'place.campus'    => ['place', 'campus|university|college|faculty|جامعة|جامعي|جامعية|كلية|حرم'],
        'place.yard'      => ['place', 'yard|garden|ساحة|حديقة'],
        'place.elevator'  => ['place', 'elevator|lift|مصعد|اسانسير'],
        'place.door'      => ['place', 'door|باب|أبواب'],
        'place.area'      => ['place', 'area|zone|منطقة'],

        // ----------------------------------------------------------- positions
        'pos.left'   => ['position', 'left|يسار|يسرى|أيسر|شمال', null, 'side'],
        'pos.right'  => ['position', 'right|يمين|يمنى|أيمن', null, 'side'],
        'pos.front'  => ['position', 'front|أمامي|أمامية|واجهة|وجه|قدامي|قدامية', null, 'depth'],
        'pos.back'   => ['position', 'back|rear|backside|ظهر|قفا|خلفي|وراني|ورانية', null, 'depth'],
        'pos.top'    => ['position', 'top|upper|أعلى|علوي|علوية|فوقاني|فوقانية', null, 'height'],
        'pos.bottom' => ['position', 'bottom|lower|أسفل|سفلي|سفلية|تحتاني|تحتانية', null, 'height'],
        'pos.inside' => ['position', 'inside|inner|داخل|جوا|جوه|جوات|داخلي|داخلية|بداخل'],
        'pos.outside' => ['position', 'outside|outer|exterior|برا|بره|خارج|خارجي|خارجية'],
        'pos.side'   => ['position', 'side|sides|جانب|جانبي|جانبية'],
        'pos.middle' => ['position', 'middle|center|centre|central|وسط|منتصف'],

        // ---------------------------------------------------------- adjectives
        'adj.small'    => ['adj', 'small|little|tiny|صغير|صغيرة|زغير|زغيرة'],
        'adj.big'      => ['adj', 'big|large|huge|كبير|كبيرة'],
        'adj.old'      => ['adj', 'old|قديم|قديمة'],
        'adj.new'      => ['adj', 'new|جديد|جديدة'],
        'adj.dark'     => ['adj', 'dark|غامق|غامقة|داكن|داكنة'],
        'adj.light'    => ['adj', 'light|فاتح|فاتحة'],
        'adj.shiny'    => ['adj', 'shiny|glossy|glitter|glittery|sparkly|لامع|لامعة|لميع|براق'],
        'adj.matte'    => ['adj', 'matte|مطفي|مات'],
        'adj.long'     => ['adj', 'long|طويل|طويلة'],
        'adj.short'    => ['adj', 'short|قصير|قصيرة'],
        'adj.colorful' => ['adj', 'colorful|colourful|multicolor|multicolour|multicolored|ملون|ملونة'],
        'adj.wireless' => ['adj', 'wireless|bluetooth|لاسلكي|لاسلكية|وايرلس|بلوتوث'],
        'adj.digital'  => ['adj', 'digital|ديجيتال|رقمي|رقمية'],
        'adj.smart'    => ['adj', 'smart|ذكي|ذكية|سمارت'],
        'adj.scientific' => ['adj', 'scientific|علمي|علمية'],
        'adj.sports'   => ['adj', 'sports|sport|sporty|رياضي|رياضية'],
        'adj.original' => ['adj', 'original|genuine|أصلي|أصلية'],
        'adj.empty'    => ['adj', 'empty|فاضي|فاضية|فارغ|فارغة'],
        'adj.double'   => ['adj', 'double|dual|دبل|مزدوج'],
        'adj.half'     => ['adj', 'half|نصف|نصه|نصها'],
        'adj.folding'  => ['adj', 'foldable|folding|folded|collapsible|بتنطوي|بينطوي|مطوي|مطوية|قابلة للطي|قابل للطي'],
        'adj.full'     => ['adj', 'full|مليان|مليانة|ممتلئ'],
        'adj.spiral'   => ['adj', 'spiral|spiral bound|wire bound|حلزوني|حلزونية|لولبي|سبايرال'],
    ],

    /* A product family names its maker. The brand is then worth nothing extra on its own:
     * "apple iphone" is one fact, not two, whoever says it. */
    'implies' => [
        'fam.iphone' => 'brand.apple', 'fam.ipad' => 'brand.apple', 'fam.macbook' => 'brand.apple',
        'fam.airpods' => 'brand.apple', 'fam.galaxy' => 'brand.samsung', 'fam.redmi' => 'brand.xiaomi',
        'fam.poco' => 'brand.xiaomi', 'fam.pixel' => 'brand.google', 'fam.thinkpad' => 'brand.lenovo',
        'fam.ideapad' => 'brand.lenovo', 'fam.inspiron' => 'brand.dell',
        
        'fam.playstation' => 'brand.sony', 'fam.xbox' => 'brand.microsoft', 'fam.kindle' => 'brand.amazon',
        'fam.gshock' => 'brand.casio', 'fam.corolla' => 'brand.toyota', 'fam.camry' => 'brand.toyota',
        'fam.elantra' => 'brand.hyundai', 'fam.sonata' => 'brand.hyundai',
        'fam.cerato' => 'brand.kia', 'fam.sportage' => 'brand.kia', 'fam.airtag' => 'brand.apple',
        'fam.matebook' => 'brand.huawei', 'fam.vivobook' => 'brand.asus', 'fam.legion' => 'brand.lenovo',
        'fam.sauvage' => 'brand.dior',
    ],

    /* What kind of thing a model family is. An iPhone is a phone: once "iPhone" is on the
     * listing or in the clue, the word "phone" says nothing more, and "iPhone" confirms a
     * recorded "phone". Never a contradiction — a Galaxy can be a tablet. */
    'kind_of' => [
        'fam.iphone' => 'item.phone', 'fam.galaxy' => 'item.phone', 'fam.redmi' => 'item.phone',
        'fam.poco' => 'item.phone', 'fam.pixel' => 'item.phone', 'fam.ipad' => 'item.tablet',
        'fam.macbook' => 'item.laptop', 'fam.thinkpad' => 'item.laptop', 'fam.ideapad' => 'item.laptop',
        'fam.inspiron' => 'item.laptop', 'fam.matebook' => 'item.laptop', 'fam.vivobook' => 'item.laptop',
        'fam.legion' => 'item.laptop', 'fam.airpods' => 'item.earphones', 'fam.gshock' => 'item.watch',
        'fam.corolla' => 'item.car', 'fam.camry' => 'item.car', 'fam.elantra' => 'item.car',
        'fam.sonata' => 'item.car', 'fam.cerato' => 'item.car', 'fam.sportage' => 'item.car',
        'fam.sauvage' => 'item.perfume',
    ],

    /* Near values people honestly confuse. Saying one for the other is neither evidence
     * nor a contradiction — it is treated as if the detail had been left out. */
    'compatible' => [
        ['color.grey', 'color.silver'], ['color.gold', 'color.rosegold'], ['color.pink', 'color.rosegold'],
        ['color.gold', 'color.yellow'], ['color.bronze', 'color.gold'], ['color.bronze', 'color.brown'], ['color.teal', 'color.blue'], ['color.teal', 'color.green'],
        ['color.beige', 'color.white'], ['color.beige', 'color.brown'], ['color.purple', 'color.pink'],
        ['mat.fabric', 'mat.cotton'], ['mat.fabric', 'mat.wool'], ['mat.fabric', 'mat.denim'],
        ['mat.fabric', 'mat.nylon'], ['mat.fabric', 'mat.velvet'], ['mat.plastic', 'mat.rubber'],
        ['mat.leather', 'mat.velvet'], ['mat.plastic', 'mat.nylon'],     // "كيس نايلون" is a plastic bag
        // a subject and the field it belongs to: "maths book" for a calculus book
        ['topic.calculus', 'topic.math'], ['topic.algebra', 'topic.math'], ['topic.statistics', 'topic.math'],
        ['topic.organic', 'topic.chemistry'], ['topic.anatomy', 'topic.biology'],
    ],

    /* Two words for one thing where usage overlaps: a "cap" is a lid or a hat, a laptop
     * "sleeve" is a case. Either may confirm the other; neither contradicts it. */
    'same_as' => [
        ['part.cap', 'part.lid'], ['part.cap', 'item.hat'], ['part.sleeve', 'part.case'], ['part.lid', 'part.case'],
        ['item.bag', 'item.backpack'], ['item.bag', 'item.handbag'], ['item.bag', 'item.suitcase'],
        ['item.card', 'item.id'], ['mark.drawing', 'detail.photo'], ['item.remote', 'item.keys'],
        ['part.box', 'part.case'],
        // a phone "case" is a "cover" / كفر; a laptop sleeve or a lid may be called either
        ['part.cover', 'part.case'], ['part.sleeve', 'part.cover'], ['part.lid', 'part.cover'],
        // "black leather bottom" / "القاعدة جلد أسود"
        ['part.base', 'pos.bottom'],
        // "keys on a ring" / "مفاتيح في حلقة", "a red tag" / "بطاقة حمراء"
        ['item.ring', 'part.keyring'], ['part.tag', 'item.card'],
        // a "label" stuck on a notebook is a «ملصق»; one sewn into a hoodie is a «تكت»
        ['part.tag', 'mark.sticker'],
    ],

    /* Shades. "Navy" and "sky blue" are both blue — either confirms a recorded "blue" —
     * but a dark shade is not a light one: "navy" for a recorded "light blue" is another
     * colour. "dark" and "light" beside any colour word say the same. */
    'dark_shades'  => 'navy|navy blue|dark blue|dark green|dark grey|dark gray|charcoal|كحلي|كحلية|نيلي|فحمي',
    'light_shades' => 'sky blue|baby blue|light blue|light green|light grey|light gray|سماوي|سماوية|لبني',
    'tones' => ['adj.dark' => 'dark', 'adj.light' => 'light'],

    /* What a motif can be ON: "cat STICKER", "a PHOTO of a cat", "ملصق قطة". Another motif
     * on the same one is another sticker, not another way of describing it. */
    'motif_carriers' => ['mark.sticker', 'mark.patch', 'mark.drawing', 'detail.logo', 'detail.photo', 'item.keychain', 'part.charm'],

    /* Accessories named after the model they are FOR: an "iPhone charger" made by Anker,
     * an "iPad case". The model there is not the maker of the thing. */
    'accessories' => ['item.charger', 'part.case', 'part.cover', 'part.cable', 'part.sleeve', 'part.box', 'part.strap', 'item.bag'],
    'for_words' => 'for|تبع|حق|بتاع|لل',

    /* Besides items, parts and motifs, these can carry a colour of their own: "yellow
     * logo", "red sticker", "blue stripes". */
    'heads_extra' => ['mark.sticker', 'mark.patch', 'mark.tape', 'mark.drawing', 'detail.logo', 'detail.text', 'detail.photo',
                      'shape.striped', 'shape.dotted', 'shape.checkered', 'shape.floral'],

    /* "shaped like a boot", "على شكل ريشة": the thing named next is a motif, and weighs
     * as one. */
    'shape_cues' => 'shaped|shape|شكل',

    /* Words that carry no evidence at all, in either text. */
    'stop' => 'a|an|the|and|but|so|if|then|than|that|this|these|those|there|here|it|its|is|are|was|were|be|been|being|do|does|did|done|doing'
        . '|have|has|had|having|i|im|ive|me|my|mine|myself|we|us|our|ours|you|your|yours|he|him|his|she|her|hers|they|them|their|theirs'
        . '|what|which|who|whom|whose|where|when|why|how|with|within|for|from|of|on|in|at|by|to|into|onto|over|about|as|also|too|very|really|quite'
        . '|just|only|some|any|all|each|every|both|few|many|much|more|most|other|another|such|same|own|got|get|gets|getting|like|likes'
        . '|think|thinks|thought|believe|believes|guess|suppose|probably|sure|certain|remember|recall|forgot|forget|forgotten'
        . '|know|knows|knew|lose|losing|found|find|finding|leave|dropped|drop|misplaced|fell|belongs|belong|belonging|owner|owners|owned'
        . '|item|items|thing|things|stuff|something|anything|everything|someone|anyone|please|thanks|thank|hello|hi|hey|dear|sir|madam|regards'
        . '|yes|yeah|yep|ok|okay|can|could|would|should|will|shall|may|might|must|need|needs|want|wants|wanted|looks|look|looking|seems|seem'
        . '|contain|contains|containing|include|includes|including|color|colour|colored|coloured|colors|colours|brand|branded|model|type|kind|sort'
        . '|made|make|makes|came|comes|come|goes|went|put|puts|keep|kept|use|used|using|bought|buy|gift|given|gave|took|take|taken'
        . '|yesterday|today|tomorrow|morning|afternoon|evening|night|tonight|week|month|year|day|ago|since|during|while|before|after|around|near|next|beside'
        . '|between|time|times|description|describe|described|details|detail|information|info|according|exactly|approximately|almost|nearly|bit|piece|pieces|pair|pairs|pack|above|below|under|underneath|beneath|behind'
        . '|slightly|somewhat|actually|basically|honestly|usually|always|ever|still|already|again|once|twice|now|later|soon|well|hope|hopefully'
        . '|student|students|personal|one|ones|thats|theres|whats|able|via|per|etc|eg|ie|else|coloring|called|says|say|said|reads|material|materials'
        . '|see|seen|saw|visible|shown|showing|shows|show|appears|appear|attached|attach|bearing|featuring|features|feature|entirely|totally|completely'
        . '|across|along|through|throughout|against|toward|towards|upon|until|till|because|however|though|although|whether|itself|somewhere'
        . '|في|من|على|إلى|الى|عن|مع|هذا|هذه|هذي|هاد|هاي|هيك|ذلك|تلك|هو|هي|هم|هن|انا|أنا|انت|أنت|نحن|احنا|اللي|الذي|التي|يلي|إن|أن|ان|انه|أنه|انها|أنها'
        . '|لأن|لانه|لأنه|كان|كانت|يكون|تكون|كنت|عند|عندي|عنده|عندها|لي|له|لها|لهم|لنا|به|بها|فيه|فيها|عليه|عليها|منه|منها|معه|معها|معي'
        . '|بس|لكن|ولكن|ثم|كمان|أيضا|ايضا|جدا|كثير|كتير|شوي|شوية|قليل|تقريبا|يعني|مثلا|حوالي|أعتقد|اعتقد|بعتقد|أظن|اظن|بظن|متأكد|متاكد|أكيد|اكيد'
        . '|wrapped|wrapping|ملفوف|ملفوفة|ملفوف عليه|ملفوف عليها'
        . '|whatsoever|anywhere|yet|anymore|لاقي|لاقيه|لاقيها|لاقيته|بلاقي|الاقي|ألاقي|لقيتها|لقينا|شفت|شفته|شفتها|شايف|شايفه|وجدتها|اجد|أجد'
        . '|بعد ظهر|قبل ظهر|وقت ظهر|صلاة ظهر|اذان ظهر|قبل ساعة|بعد ساعة|نص ساعة|ربع ساعة|كم ساعة|دار نشر|عطلة|إجازة'
        . '|single|nothing but|nothing except|nothing other than|غير هيك|غير ذلك|غير هذا|غير هاد|غير كده'
        . '|ما في غير|مافي غير|ما فيه غير|ما فيها غير|ما عليه غير|ما عليها غير'
        . '|ضيعت|ضيعته|ضيعتها|فقدت|فقدته|فقدتها|نسيت|نسيته|نسيتها|تركت|تركته|تركتها|وقع|وقعت|لقيت|لقيته|وجدت|وجدته|موجود|موجودة|يوجد|توجد'
        . '|لون|لونه|لونها|ألوان|الوان|نوع|نوعه|نوعها|موديل|ماركة|شكله|شكلها|حجم|حجمه|صنع|مصنوع|مصنوعة|عبارة|غرض|غرضي|شي|شيء|اشي|إشي|حاجة'
        . '|ملك|ملكي|تبعي|تبعتي|حقي|حقتي|بتاعي|بتاعتي|خاص|خاصة|خاصتي|صاحب|صاحبه|صاحبها|مالك|سمحت|رجاء|شكرا|مرحبا|السلام|عليكم'
        . '|أمس|امس|امبارح|مبارح|اليوم|بكرا|بكرة|الصبح|المسا|الليل|يوم|قبل|بعد|منذ|تحت|فوق|ورا|وراء|خلف|قدام|أمام|زمان|بالضبط|بالزبط|هون|هناك|هنا|وين|كيف|ليش|شو|ماذا|هل|نعم|ايوه|اه|طيب|تمام|اوك'
        . '|كل|بعض|أي|اي|نفس|مثل|زي|كأنه|كانه|حتى|إذا|اذا|لما|عشان|علشان|لانو|بسبب|وصف|اوصف|تفاصيل|تفصيل|معلومات|طالب|طالبة|طلاب|واحد|واحدة|وحدة'
        . '|و|ف|ب|ل|ك|ا|ما|قد|لقد|عليهم|فيهم|هكذا|ذات|ذو|تبع|تبعه|تبعها|فيني|معاي|معايا|اني|إني|انو|إنو|اشتريت|اشتريته|هدية|متذكر|عارف|عارفة|بعرف|اعرف|أعرف|اذكر|أذكر|بتذكر|فاكر|فاكرة|فقط|يكن|تكن|لدي|لديه|لديها|مادة|خامة|الخامة|معهم|معهن|مني|منك|منهم|ضاعوا|ضاعو|راح|راحت|راحوا|قطعة|قطع|زوج|حبة|تبعون|تبعتي|هاد|هادا|هاي|هدول|منيح|جنب|قرب|بجانب|حد|عندك|فردة|فردتين|حوالين|عبر|ضمن|لدى|عليهن|فيهن|أحد|أحدها|أحدهم|إحدى|احداها|منهن',

    /* A negator reverses the detail that follows it: "not red", "no sticker", "بدون كفر".
     * Negating a detail the clue records is a contradiction; so is asserting a detail the
     * clue records as absent. Longer phrases are matched before single words. */
    'negators' => 'not|no|without|never|none|nothing|neither|nor|non|isnt|doesnt|dont|wasnt|werent|hasnt|hadnt|havent|didnt|arent|cant|wont|aint|lacks|lacking|minus'
        . '|zero|hardly any|barely any|scarcely any|almost no|next to no|مستحيل'
        . '|cannot|couldnt|doesnt have|dont have|didnt have|doesnt come with|didnt come with|hasnt got|havent got|hasnt any'
        . '|there isnt|there arent|there wasnt|there werent|free of|free from'
        . '|مش|مو|موش|ليس|ليست|لا|بدون|بلا|دون|غير|لم|لن|مافي|مافيه|مافيها|مفيش|مافيش|ماله|مالها|ماكو'
        . '|من غير|ما في|ما فيه|ما فيها|ما عليه|ما عليها|ما فيش|ما به|ما بها|لا يوجد|لا توجد|ما عنده|ما عندها|ما إله|ما الها'
        . '|ما معه|ما معها|خالي من|خالية من|عدم وجود',

    /* These stand for the thing itself, so the verb after them does not end the denial:
     * "nothing is broken", "none are missing". */
    'subject_negators' => 'nothing|none|neither',

    /* These deny that a thing is THERE, so in "no red sticker" it is the sticker that is
     * denied and its colour says nothing. ("not red" denies the colour.) */
    'existence_negators' => 'no|without|none|nothing|lacks|lacking|minus|zero|hardly any|barely any|scarcely any|almost no|next to no'
        . '|doesnt have|dont have|didnt have|doesnt come with|didnt come with|hasnt got|havent got|hasnt any'
        . '|there isnt|there arent|there wasnt|there werent|free of|free from'
        . '|بدون|بلا|دون|من غير|مافي|مافيه|مافيها|مفيش|مافيش|ماله|مالها|ماكو'
        . '|ما في|ما فيه|ما فيها|ما عليه|ما عليها|ما فيش|ما به|ما بها|لا يوجد|لا توجد|ما عنده|ما عندها|ما إله|ما الها|ما معه|ما معها'
        . '|خالي من|خالية من|عدم وجود',

    /* After a negator these mean "I am not certain", not "it is not so". */
    'negation_exempt' => 'sure|certain|remember|recall|know|only|just|متأكد|متذكر|عارف|عارفة|بعرف|أعرف|أذكر|بتذكر|فاكر|فاكرة|فقط',

    /* A negator followed by one of these belongs to another sentence ("no, it is red"). */
    'negation_cancel' => 'it|its|is|was|i|im|this|that|there|هو|هي|هذا|هذه|انا|أنا',

    /* "X or Y" between two values of one attribute is a guess, not a description. */
    'alternators' => 'or|either|أو|او|ولا|يا',

    /* A hedge between two values of ONE attribute is the same guess: "red, maybe blue",
     * "احمر يمكن ازرق". Between two different kinds of detail ("a scratch, maybe a dent")
     * it is only an owner who is not sure of the second one. */
    'soft_alternators' => 'maybe|perhaps|possibly|ربما|يمكن|ممكن|أم',

    /* After a mark or a part these deny it: "scratch free", "crack-free". */
    'post_negators' => 'free',

    /* "I can't FIND MY wallet", "haven't SEEN MY keys", "مش لاقي شنطتي": after a negator
     * these tell how the item was lost and deny nothing — as long as it is the item itself
     * that cannot be found ("can't see any logo" still denies the logo). */
    'find_verbs' => 'find|found|finding|locate|located|see|seen|saw|spot|spotted'
        . '|لاقي|لاقيه|لاقيها|لاقيته|لقيت|لقيته|لقيتها|لقينا|بلاقي|الاقي|ألاقي|شفت|شفته|شفتها|شايف|شايفه|وجدت|وجدته|وجدتها|اجد|أجد',
    'possessives' => 'my|our',

    /* Beside a day of the month these are months ("14 May", "3 mar", "٥ نيسان"); anywhere
     * else "may" is a verb, "نيسان" a car maker and "رمضان" somebody's name. */
    'months_beside_a_day' => 'may|mar|نيسان|رمضان|شعبان|شوال|رجب|محرم',

    /* Words that announce an identifier. They carry no evidence themselves; the number or
     * code that follows becomes an exact, REQUIRED identifier. */
    'digit_cues' => 'ending|ends|end|ended|last|digits|digit|number|numbers|num|nr|serial|sn|imei|code|pin|plate|ref|reference'
        . '|رقم|أرقام|ارقام|رقمه|رقمها|ينتهي|تنتهي|بينتهي|بتنتهي|منتهي|آخر|اخر|نهايته|نهايتها|خانات|خانة|كود|سيريال|تسلسلي|مرجع',

    /* Concepts after which a short token, code or number is engraved or written text: an
     * exact, REQUIRED identifier ("initials NG"). A longer word after a 'name' cue is a
     * name: compared exactly, weighted heavily, but not mandatory. */
    'id_cues'   => ['detail.initials', 'mark.engraving'],
    'name_cues' => ['detail.name'],

    /* Right after a word for initials or for a name, these continue the sentence and are
     * never the initials or the name themselves: "initials ON the back", "اسم على الغلاف".
     * Any other short word there is ("initials am", "initials it", "initials hp"). */
    'cue_followers' => 'on|in|of|at|is|are|was|were|and|or|to|by|as|for|the|a|an|from|with|that|which|but|so|not|no|nor|if|its'
        . '|inside|outside|there|here|too|also|only|just|i|my|his|her|their'
        . '|في|من|على|علي|عن|مع|هو|هي|او|أو|و|ب|ل|ك|ف|ا|ما|لا|يا|عليه|عليها|فيه|فيها|انه|انها|كان|كانت|هذا|هذه|اللي|الذي|التي',

    /* After one of these a single letter is the letter itself: "the letter a", "حرف و". */
    'one_letter_words' => 'letter|حرف',

    /* Where written text stands: after "it SAYS …", after or before a mark of writing
     * ("WRITTEN …", "… is ENGRAVED"), with "on it" in between in Arabic ("مكتوب عليه …"). */
    'text_cues'   => 'says|saying|reads|reading',
    'on_it_words' => 'عليه|عليها|فيه|فيها|عليهم',
    'text_marks'  => ['mark.written', 'mark.engraving'],

    /* Things that carry a number as a label, not a count: "8th edition", "chapter 5",
     * "الطبعة الثامنة". Two different numbers on the same label contradict each other. */
    'numbered' => ['detail.edition', 'detail.chapter', 'detail.generation', 'detail.series', 'detail.version', 'detail.volume', 'part.page'],

    /* Ordinals. Beside a thing they are a label ("first page", "أول صفحة"); anywhere
     * else they are filler. */
    'ordinal_words' => [
        'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7,
        'eighth' => 8, 'ninth' => 9, 'tenth' => 10, 'eleventh' => 11, 'twelfth' => 12,
        'أول' => 1, 'اولى' => 1, 'الأول' => 1, 'ثاني' => 2, 'ثانية' => 2, 'ثالث' => 3, 'ثالثة' => 3, 'رابع' => 4, 'رابعة' => 4,
        'خامس' => 5, 'خامسة' => 5, 'سادس' => 6, 'سادسة' => 6, 'سابع' => 7, 'سابعة' => 7, 'ثامن' => 8, 'ثامنة' => 8,
        'تاسع' => 9, 'تاسعة' => 9, 'عاشر' => 10, 'عاشرة' => 10,
    ],

    /* Between a part and its colour these do not break the link: "the strap is brown",
     * "الغطاء لونه أحمر". */
    'links' => 'is|are|was|were|color|colour|colored|coloured|لون|لونه|لونها|كان|كانت|هو|هي',

    /* "الغطاء ضايع", "the cap is gone": said of a part or an accessory these mean it is not
     * there — the same as "no cap". Anywhere else they are the story of how the item was
     * lost, and are ignored. (The word "missing" itself is the concept mark.missing.) */
    'gone_words' => 'ضايع|ضايعة|مفقود|مفقودة|ضاع|ضاعت|lost|gone',

    /* "ONE button is missing", "a key is missing": part of a set is gone, so the buttons
     * and the keys are still there. With one of these the absence stays a mark on a thing
     * that exists; without one ("the charger is missing") the thing itself is absent. */
    'some_of' => 'a|an|one|some|another|each|few|several|couple|single|واحد|واحدة|كم|بعض|احد|احدى',

    /* After a negator and a thing, these say the thing is not there: "the charger is not
     * INCLUDED", "القلم مش معه". */
    'presence_words' => 'there|included|present|معه|معها|معاه|معاها|موجود|موجودة',

    /* What may stand between "missing" and the thing that is missing: "missing ITS cap". */
    'determiners' => 'the|its|a|an|my|his|her|their|one|some|another',

    /* A year after one of these is part of the story ("bought in 2021"), not a detail of
     * the item ("the date 2021 engraved inside"). */
    'story_before_year' => 'in|since|from|during|around|before|after|until|till|في|من|منذ|قبل|بعد|حتى|لغاية',

    /* A word read differently after a particular concept: "عضوية" is a membership, but
     * "كيمياء عضوية" is organic chemistry. [word, the concept before it, the reading] */
    'readings_after' => [
        ['عضوية', 'topic.chemistry', 'topic.organic'],
        // "دفتر سلك" is a spiral notebook, not a notebook and a cable
        ['سلك', 'item.notebook', 'adj.spiral'],
    ],

    /* A word that is one thing on its own and a PART of a thing named earlier in the same
     * text: [word, the things that have such a part, id it is read as]. «سحابه» is a cloud,
     * but in the description of a bag or a jacket it is "its zipper" ("جاكيت اسود وسحابه
     * مكسور") — unless it stands where a motif stands: after a sticker, a drawing, a shape
     * word or "عليها" ("شنطة عليها سحابة", "ملصق سحابة", "على شكل سحابة"). */
    'readings_with' => [
        ['سحابه', ['item.bag', 'item.backpack', 'item.handbag', 'item.suitcase', 'item.pencilcase', 'item.wallet',
                   'item.jacket', 'item.hoodie', 'item.sweater', 'item.pants'], 'part.zip'],
    ],

    /* "give it back": after one of these, "back" is not a side of the item. */
    'back_after' => 'it|them|get|got|give|gave|want|need|bring|brought|come|came|go|went|be|send|sent|have|take',

    /* Places that carry a number of their own. A number beside one is where the item was
     * ("room 204", "قاعة رقم 5"), never part of what it is. A campus or a faculty is not
     * numbered: "الرقم الجامعي 20211847" is an identifier. */
    'numbered_places' => ['place.room', 'place.floor', 'place.gate', 'place.building', 'place.lab', 'place.bus',
                          'place.parking', 'place.door', 'place.elevator', 'place.stairs', 'place.corridor',
                          'place.table', 'place.chair'],

    /* "size M", "مقاس 42": the next token is a size, compared exactly. */
    'size_cues' => 'size|sized|sz|مقاس|قياس|سايز|نمرة|المقاس',
    'cued_sizes' => [
        's' => 'size.s', 'small' => 'size.s', 'صغير' => 'size.s', 'صغيرة' => 'size.s',
        'm' => 'size.m', 'وسط' => 'size.m', 'متوسط' => 'size.m',
        'l' => 'size.l', 'large' => 'size.l', 'كبير' => 'size.l', 'كبيرة' => 'size.l',
    ],

    /* unit word => kind. A number followed by a unit is a quantity of that kind, and two
     * different quantities of one kind contradict each other ("128 GB" against "256 GB").
     * The words in 'glued_only' count only when written against the digits ("65w"). */
    'units' => [
        'gb' => 'gb', 'giga' => 'gb', 'gig' => 'gb', 'gigs' => 'gb', 'gigabyte' => 'gb', 'gigabytes' => 'gb',
        'جيجا' => 'gb', 'جيجابايت' => 'gb', 'غيغا' => 'gb', 'غيغابايت' => 'gb', 'قيقا' => 'gb', 'جيغا' => 'gb',
        'جيقا' => 'gb', 'جي بي' => 'gb', 'قيقابايت' => 'gb', 'جيجه' => 'gb',
        'tb' => 'tb', 'tera' => 'tb', 'terabyte' => 'tb', 'terabytes' => 'tb', 'تيرا' => 'tb', 'تيرابايت' => 'tb',
        'mb' => 'mb', 'mega' => 'mb', 'megabyte' => 'mb', 'megabytes' => 'mb', 'ميجا' => 'mb', 'ميغا' => 'mb', 'ميجابايت' => 'mb',
        'mah' => 'mah', 'ملي امبير' => 'mah', 'مللي امبير' => 'mah', 'ميلي امبير' => 'mah', 'ملي أمبير' => 'mah', 'امبير' => 'mah', 'أمبير' => 'mah',
        'inch' => 'inch', 'inches' => 'inch', 'انش' => 'inch', 'إنش' => 'inch', 'بوصة' => 'inch', 'هنش' => 'inch',
        'cm' => 'cm', 'سم' => 'cm', 'سنتي' => 'cm', 'سنتيمتر' => 'cm',
        'mm' => 'mm', 'ملم' => 'mm', 'مم' => 'mm',
        'kg' => 'kg', 'كيلو' => 'kg', 'كغم' => 'kg', 'g' => 'g',
        'ml' => 'ml', 'مل' => 'ml', 'liter' => 'l', 'litre' => 'l', 'liters' => 'l', 'litres' => 'l', 'لتر' => 'l',
        'watt' => 'w', 'watts' => 'w', 'واط' => 'w', 'w' => 'w',
        'megapixel' => 'mp', 'megapixels' => 'mp', 'mp' => 'mp', 'ميجابكسل' => 'mp',
        'hz' => 'hz',
        'am' => 'time', 'pm' => 'time', 'oclock' => 'time',
        'days' => 'dur', 'weeks' => 'dur', 'hours' => 'dur', 'hour' => 'dur', 'months' => 'dur', 'years' => 'dur',
        'hrs' => 'dur', 'mins' => 'dur', 'يومين' => 'dur', 'اسبوعين' => 'dur', 'شهرين' => 'dur', 'ساعتين' => 'dur', 'دقيقتين' => 'dur', 'سنتين' => 'dur',
        'minutes' => 'dur', 'minute' => 'dur', 'أيام' => 'dur', 'ايام' => 'dur', 'اسبوع' => 'dur', 'أسبوع' => 'dur',
        'أسابيع' => 'dur', 'شهر' => 'dur', 'أشهر' => 'dur', 'شهور' => 'dur', 'سنة' => 'dur', 'سنين' => 'dur', 'سنوات' => 'dur',
        'دقيقة' => 'dur', 'دقائق' => 'dur',
        'jd' => 'money', 'jod' => 'money', 'jds' => 'money', 'dinar' => 'money', 'dinars' => 'money', 'دينار' => 'money', 'دنانير' => 'money', 'ليرة' => 'money',
        'dollar' => 'money', 'dollars' => 'money', 'دولار' => 'money',
        'percent' => 'pct',
    ],
    'glued_only' => ['w', 'mp', 'hz', 'am', 'pm', 'g'],
    /* Unit kinds that describe the story, not the item: never a contradiction. */
    'chatter_units' => ['time', 'dur', 'pct'],

    /* "16 GB RAM" is memory, not storage: a different detail from the phone's capacity. */
    'ram_words' => 'ram|رام|رامات',

    /* A bare number after one of these, or before one of the second list, belongs to the
     * story of the loss and not to the item: "around 3", "row 3", "paid 20", "3 العصر".
     * It is neither evidence nor a contradiction. */
    'story_before_number' => 'at|around|about|approximately|approx|circa|by|before|after|since|until|till|past'
        . '|row|seat|year|level|class|section|group|lecture|period|semester|term|locker|platform|age|aged'
        . '|paid|cost|costs|price|priced|worth'
        . '|حوالي|تقريبا|قبل|بعد|منذ|لحد|لغاية|حتى|صف|مقعد|سنة|مستوى|شعبة|محاضرة|فصل|خزانة|عمري|عمره|يوم'
        . '|بسعر|سعره|سعرها|دفعت|حقه|حقها|ثمنه|ثمنها',
    'story_after_number' => 'oclock|ish|morning|afternoon|evening|tonight|noon|ago|old|day|week|month|يوم'
        . '|العصر|الصبح|الظهر|المغرب|العشا|العشاء|الفجر|بالليل|الليل|صباحا|مساء|ظهرا|عصرا|المسا',

    /* "last 4 digits": before one of these a number says how many, not which. */
    'digit_count_words' => 'digits|digit|numbers|أرقام|ارقام|خانات|خانة',

    /* "the last 2 pages": after one of these a small number before a thing counts it. */
    'last_words' => 'last|آخر|اخر',

    /* A number beside a month is a date: part of the story, never part of the item. */
    'months' => 'january|february|march|april|june|july|august|september|october|november|december'
        . '|jan|feb|apr|jun|jul|aug|sep|sept|oct|nov|dec'
        . '|يناير|فبراير|مارس|ابريل|مايو|يونيو|يوليو|اغسطس|سبتمبر|اكتوبر|نوفمبر|ديسمبر'
        . '|كانون|شباط|آذار|أيار|حزيران|تموز|آب|أيلول|تشرين',

    /* Real words that sit one letter away from a colour, material or brand. They are
     * never auto-corrected: "blank pages" is not a black notebook. */
    'not_typos' => 'blank|block|blocks|greek|medal|medals|steal|sliver|clean|cleaned|casino|goggle|goggles|apply|ample'
        . '|sonny|irony|allow|alley|steep|robber|gloss|glossy|grass|mental|beast|boats|write|whine|whit|bluer|brow|brows'
        . '|golf|golfer|crown|crowns|lather|father|ladder|either|pager|piper|clothe|clothes|clots|woody|woods|woolly'
        . '|mettle|petal|stele|purely|whites|blacks|reds|blues|greens|greys|grays|pinky|tanned|olives|peach|beach|range|orangey'
        // every common English word a dictionary lists within one slip of a brand, model,
        // colour or material above: "audio" is not Audi, "switch" not Swatch, "carry" not Camry
        . '|anger|asker|audio|audit|beat|cannon|canoe|canyon|chancel|channel|chapel|chewy|converge|crock|crocus|dwell|facer|fader'
        . '|faker|fiber|fibre|lewis|packer|parser|porker|racer|raker|rater|raver|raze|razor|realm|rebook|role|stony|snatch|swath'
        . '|switch|tammy|tummy|vista|cram|creak|creaky|nudge|blush|blown|brawn|cameo|greed|greet|minty|gravy|violent|starlet'
        . '|solver|cleat|whiten|carry|kindly|lesion|salvage|sausage|savage|shortage|clot|ferry|fluff|flurry|fury|allay|allot'
        . '|ally|meal|meta|steed|steer|carbon|pacer|paler|pamper|pauper|paver|payer|rubbed|knitter|lithe|minim|limey',

    /* "I left it in the library": after one of these, or before one of the second
     * list, "left" is the verb and not the side. */
    'left_after'  => 'i|we|he|she|they|you|have|has|had|was|were|been|got|just|accidentally|who',
    'left_before' => 'it|them|my|mine|behind|this|that',

    /* A bare number with one of these values is read as storage in GB. It is what lets
     * "256", "256G", "256 GB" and "٢٥٦ جيجا" be one detail, and what makes "128" a
     * contradiction of "256 GB" instead of an unrelated number. */
    'storage_sizes' => [32, 64, 128, 256, 512, 1024],

    /* Spelled-out numbers. They stand for a number where digits would be one: as a COUNT
     * of things ("two keys"), before a unit ("twenty dinar", "عشرين دينار") and inside a
     * model name ("iPhone fifteen Pro"). Anywhere else they are filler ("the last four
     * digits are 4821"). "twenty five", "خمسة عشر" and "خمسة وعشرين" are joined. */
    'number_words' => [
        'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16,
        'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'thirty' => 30, 'forty' => 40,
        'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90, 'hundred' => 100,
        'احدعش' => 11, 'حدعش' => 11, 'اطنعش' => 12, 'اثنعش' => 12, 'اتنعش' => 12, 'ثلاثطعش' => 13, 'تلطعش' => 13,
        'تلتطعش' => 13, 'اربعطعش' => 14, 'خمسطعش' => 15, 'ستطعش' => 16, 'سبعطعش' => 17, 'ثمنطعش' => 18,
        'تمنطعش' => 18, 'تسعطعش' => 19, 'عشرين' => 20, 'عشرون' => 20, 'ثلاثين' => 30, 'ثلاثون' => 30, 'تلاتين' => 30,
        'اربعين' => 40, 'أربعون' => 40, 'خمسين' => 50, 'خمسون' => 50, 'ستين' => 60, 'ستون' => 60, 'سبعين' => 70,
        'سبعون' => 70, 'ثمانين' => 80, 'ثمانون' => 80, 'تمانين' => 80, 'تسعين' => 90, 'تسعون' => 90, 'مائة' => 100,
        'اثنين' => 2, 'اثنان' => 2, 'اتنين' => 2, 'ثنتين' => 2, 'اثنتين' => 2, 'ثلاث' => 3, 'ثلاثة' => 3, 'تلات' => 3, 'تلاتة' => 3,
        'اربع' => 4, 'أربع' => 4, 'اربعة' => 4, 'أربعة' => 4, 'خمس' => 5, 'خمسة' => 5, 'ست' => 6, 'ستة' => 6,
        'سبع' => 7, 'سبعة' => 7, 'ثمان' => 8, 'ثماني' => 8, 'ثمانية' => 8, 'تمن' => 8, 'تمانية' => 8,
        'تسع' => 9, 'تسعة' => 9, 'عشر' => 10, 'عشرة' => 10,
    ],

    /* Letters with dots between them are initials ("N.G.", "م.ع") — except these, which
     * are ordinary abbreviations and are read as the plain word. */
    'dotted_words' => 'eg|ie|ps|nb|aka|vs|etc|us|uk|usa|uae|ok|صب|قم',

    /* Run-together spellings, split before anything else is looked up. */
    'expand' => [
        'promax' => 'pro max', 'بروماكس' => 'برو ماكس', 'برومكس' => 'برو ماكس', 'proplus' => 'pro plus',
        'airpodspro' => 'airpods pro', 'macbookpro' => 'macbook pro', 'macbookair' => 'macbook air',
        'ipadpro' => 'ipad pro', 'ipadair' => 'ipad air', 'ipadmini' => 'ipad mini',
    ],
];
