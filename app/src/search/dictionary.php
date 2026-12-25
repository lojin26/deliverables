<?php
/**
 * Bilingual search dictionary — DATA ONLY.
 *
 * This file is a list of *concepts*. A concept is one idea ("a wristwatch", "the colour
 * red", "the brand Apple") together with every way a student at this university might
 * type it: English, Arabic, the plural, the common misspelling, and the usual Arabic
 * transliteration of an English brand.
 *
 * HOW TO EXTEND IT
 * ----------------
 * Add a row. That is the whole procedure — the search algorithm never changes.
 *
 *     'umbrella' => ['umbrella', 'umbrellas', 'شمسية', 'شمسيه', 'مظلة', 'مظله'],
 *
 * Rules for the terms you add:
 *   - Write them the natural way. They are passed through Normalizer::normalize(), so
 *     you do not need to worry about hamza, diacritics, ة vs ه, or capital letters:
 *     'أبل', 'ابل' and 'آبل' all reduce to the same thing by themselves.
 *   - A term may contain spaces ('smart watch', 'لاب توب'). Multi-word terms are matched
 *     before single words, so 'لاب توب' is recognised as one concept and not as two.
 *   - Put every language in the SAME concept. That — and only that — is what makes a
 *     search in Arabic return English results and the other way round.
 *   - Keep each concept to one idea. Lumping "phone" and "charger" together would make a
 *     search for one return the other.
 *
 * WHAT THIS IS NOT
 * ----------------
 * It is a hand-written dictionary, not a translation service. It knows the words that are
 * in it and nothing else. A word that appears in neither language's list is still matched
 * literally (and with typo tolerance), so an unknown word never breaks the search — it
 * simply does not gain a cross-language partner. The honest limitations are listed in
 * `phase3-verification/docs/search-guide.md`.
 *
 * No network, no API key and no external service is involved.
 */
declare(strict_types=1);

return [

    // ---------------------------------------------------------------- brands
    'brand.apple'      => ['apple', 'ابل', 'أبل', 'آبل', 'أپل', 'ايبل'],
    'brand.samsung'    => ['samsung', 'سامسونج', 'سامسونغ', 'سامسنج'],
    'brand.huawei'     => ['huawei', 'هواوي', 'هواوى'],
    'brand.xiaomi'     => ['xiaomi', 'redmi', 'شاومي', 'شيومي', 'ريدمي'],
    'brand.oppo'       => ['oppo', 'اوبو', 'أوبو'],
    'brand.nokia'      => ['nokia', 'نوكيا'],
    'brand.sony'       => ['sony', 'سوني', 'سونى'],
    'brand.lenovo'     => ['lenovo', 'لينوفو'],
    'brand.hp'         => ['hp', 'hewlett', 'اتش بي', 'إتش بي'],
    'brand.dell'       => ['dell', 'ديل'],
    'brand.asus'       => ['asus', 'اسوس', 'أسوس'],
    'brand.acer'       => ['acer', 'ايسر', 'أيسر'],
    'brand.lg'         => ['lg', 'ال جي'],
    'brand.anker'      => ['anker', 'انكر', 'أنكر'],
    'brand.jbl'        => ['jbl', 'جي بي ال'],
    'brand.casio'      => ['casio', 'كاسيو'],
    'brand.rolex'      => ['rolex', 'رولكس'],
    'brand.adidas'     => ['adidas', 'اديداس', 'أديداس'],
    'brand.nike'       => ['nike', 'نايك', 'نايكي'],

    // ------------------------------------------------------------ electronics
    'device.phone'     => ['phone', 'phones', 'mobile', 'mobiles', 'cellphone', 'smartphone',
                           'هاتف', 'هواتف', 'جوال', 'جوالات', 'موبايل', 'موبايلات', 'تلفون', 'محمول'],
    'device.iphone'    => ['iphone', 'ايفون', 'أيفون', 'آيفون', 'ايفن'],
    'device.watch'     => ['watch', 'watches', 'wristwatch', 'smartwatch', 'smart watch',
                           'ساعة', 'ساعه', 'ساعات', 'واتش', 'ووتش', 'ساعة ذكية', 'ساعه ذكيه'],
    // "notebook" is deliberately NOT listed here, even though it can mean a laptop.
    // On a campus the paper kind is far more common, and listing it in both places made
    // a search for "laptop" return a handwritten notebook. It belongs to book.notebook.
    'device.laptop'    => ['laptop', 'laptops', 'macbook', 'ultrabook',
                           'لابتوب', 'لاب توب', 'لابتوپ', 'حاسوب محمول', 'كمبيوتر محمول', 'ماك بوك'],
    'device.computer'  => ['computer', 'pc', 'desktop', 'كمبيوتر', 'حاسوب', 'حاسب'],
    'device.tablet'    => ['tablet', 'tablets', 'ipad', 'تابلت', 'تاب', 'ايباد', 'أيباد', 'لوحي'],
    'device.headphones'=> ['headphone', 'headphones', 'earphone', 'earphones', 'earbud', 'earbuds',
                           'airpod', 'airpods', 'headset',
                           'سماعة', 'سماعه', 'سماعات', 'ايربودز', 'أيربودز', 'ايربود', 'هيدفون'],
    'device.charger'   => ['charger', 'chargers', 'adapter', 'cable', 'cord',
                           'شاحن', 'شواحن', 'شاحنه', 'شاحنة', 'كيبل', 'كابل', 'وصلة', 'وصله', 'محول'],
    'device.powerbank' => ['powerbank', 'power bank', 'باور بنك', 'بنك طاقة', 'بنك طاقه', 'شاحن متنقل'],
    'device.usb'       => ['usb', 'flash', 'flashdrive', 'flash drive', 'memory', 'memorystick',
                           'فلاش', 'فلاشة', 'فلاشه', 'ذاكرة', 'ذاكره', 'يو اس بي'],
    'device.camera'    => ['camera', 'cameras', 'كاميرا', 'كاميرات', 'آلة تصوير'],
    'device.calculator'=> ['calculator', 'calculators', 'آلة حاسبة', 'اله حاسبه', 'حاسبة', 'حاسبه', 'كالكوليتر'],
    'device.mouse'     => ['mouse', 'ماوس', 'فأرة', 'فاره'],
    'device.keyboard'  => ['keyboard', 'كيبورد', 'لوحة مفاتيح', 'لوحه مفاتيح'],
    'device.speaker'   => ['speaker', 'speakers', 'مكبر صوت', 'سبيكر', 'سماعة بلوتوث'],

    // -------------------------------------------------------------- documents
    // The bare word 'بطاقة' (card) is left to doc.card below. Keeping it here as well
    // widened both concepts at once; the specific phrases are what identify this one, and
    // doc.card's English side still reaches every report with "card" in it.
    'doc.id'           => ['id', 'identity', 'identification', 'idcard', 'id card',
                           'هوية', 'هويه', 'بطاقة هوية', 'بطاقه هويه', 'اثبات شخصية', 'إثبات شخصية'],
    'doc.universityid' => ['university id', 'student id', 'student card', 'campus card',
                           'هوية جامعية', 'هويه جامعيه', 'بطاقة جامعية', 'بطاقه جامعيه', 'بطاقة طالب', 'بطاقه طالب'],
    'doc.librarycard'  => ['library card', 'بطاقة مكتبة', 'بطاقه مكتبه'],
    'doc.driving'      => ['driving licence', 'driving license', 'licence', 'license',
                           'رخصة', 'رخصه', 'رخصة قيادة', 'رخصه قياده'],
    'doc.passport'     => ['passport', 'جواز', 'جواز سفر'],
    'doc.card'         => ['card', 'cards', 'بطاقة', 'بطاقه', 'بطاقات', 'كرت', 'كروت'],
    'doc.bankcard'     => ['bank card', 'credit card', 'debit card', 'visa', 'mastercard',
                           'بطاقة بنكية', 'بطاقه بنكيه', 'بطاقة ائتمان', 'فيزا', 'ماستركارد'],
    'doc.paper'        => ['paper', 'papers', 'document', 'documents', 'file', 'folder',
                           'ورقة', 'ورقه', 'اوراق', 'أوراق', 'ملف', 'ملفات', 'مستند', 'مستندات'],

    // ------------------------------------------------------------------- bags
    'bag.bag'          => ['bag', 'bags', 'حقيبة', 'حقيبه', 'حقائب', 'شنطة', 'شنطه', 'شنط', 'جنطة'],
    'bag.backpack'     => ['backpack', 'backpacks', 'rucksack', 'schoolbag',
                           'حقيبة ظهر', 'حقيبه ظهر', 'باكباك', 'شنطة ظهر'],
    'bag.handbag'      => ['handbag', 'purse', 'حقيبة يد', 'حقيبه يد', 'شنطة يد'],
    'bag.totebag'      => ['tote', 'totebag', 'tote bag', 'حقيبة قماش', 'حقيبه قماش'],
    'bag.wallet'       => ['wallet', 'wallets', 'billfold',
                           'محفظة', 'محفظه', 'محافظ', 'جزدان', 'كيس نقود'],
    'bag.pencilcase'   => ['pencil case', 'pencilcase', 'مقلمة', 'مقلمه'],

    // ------------------------------------------------------------------- keys
    'key.keys'         => ['key', 'keys', 'keychain', 'key chain', 'keyring', 'key ring',
                           'مفتاح', 'مفاتيح', 'ميدالية', 'ميداليه', 'ميدالية مفاتيح', 'سلسلة مفاتيح'],
    'key.carkey'       => ['car key', 'carkey', 'keyfob', 'key fob', 'remote',
                           'مفتاح سيارة', 'مفتاح سياره', 'ريموت'],

    // ------------------------------------------------------------------ books
    'book.book'        => ['book', 'books', 'textbook', 'textbooks',
                           'كتاب', 'كتب', 'مقرر', 'مرجع'],
    'book.notebook'    => ['notebook', 'notebooks', 'copybook', 'note book',
                           'دفتر', 'دفاتر', 'كشكول', 'كراسة', 'كراسه'],
    'book.pen'         => ['pen', 'pens', 'pencil', 'pencils', 'marker',
                           'قلم', 'اقلام', 'أقلام', 'قلم رصاص', 'ماركر'],

    // --------------------------------------------------------------- clothing
    'cloth.clothes'    => ['clothes', 'clothing', 'garment', 'ملابس', 'ثياب', 'لبس'],
    'cloth.jacket'     => ['jacket', 'jackets', 'coat', 'blazer', 'جاكيت', 'جاكت', 'معطف', 'بالطو'],
    'cloth.hoodie'     => ['hoodie', 'hoodies', 'sweatshirt', 'sweater', 'pullover',
                           'هودي', 'هوديه', 'كنزة', 'كنزه', 'بلوفر', 'سويتر'],
    'cloth.shirt'      => ['shirt', 'shirts', 'tshirt', 't shirt', 'قميص', 'تيشيرت', 'تي شيرت'],
    'cloth.scarf'      => ['scarf', 'shawl', 'وشاح', 'شال', 'كوفية', 'كوفيه'],
    'cloth.hijab'      => ['hijab', 'headscarf', 'حجاب', 'طرحة', 'طرحه', 'اسدال'],
    'cloth.cap'        => ['cap', 'caps', 'hat', 'قبعة', 'قبعه', 'كاب', 'طاقية', 'طاقيه'],
    'cloth.shoes'      => ['shoe', 'shoes', 'sneaker', 'sneakers', 'trainers', 'boots',
                           'حذاء', 'احذية', 'أحذية', 'جزمة', 'جزمه', 'كوتشي', 'بوط'],
    'cloth.gloves'     => ['glove', 'gloves', 'قفاز', 'قفازات', 'كفوف'],
    'cloth.belt'       => ['belt', 'حزام', 'احزمة'],

    // --------------------------------------------------------------- jewelry
    'jewel.jewelry'    => ['jewelry', 'jewellery', 'مجوهرات', 'حلي', 'اكسسوارات ذهب'],
    'jewel.ring'       => ['ring', 'rings', 'خاتم', 'خواتم', 'محبس'],
    'jewel.bracelet'   => ['bracelet', 'bangle', 'اسورة', 'أسورة', 'اساور', 'سوار', 'غويشة'],
    'jewel.necklace'   => ['necklace', 'chain', 'pendant', 'قلادة', 'قلاده', 'سلسلة', 'سلسله', 'عقد'],
    'jewel.earring'    => ['earring', 'earrings', 'حلق', 'اقراط', 'أقراط'],

    // ------------------------------------------------------------ accessories
    'acc.accessory'    => ['accessory', 'accessories', 'اكسسوار', 'إكسسوار', 'اكسسوارات', 'إكسسوارات'],
    'acc.glasses'      => ['glasses', 'eyeglasses', 'spectacles', 'sunglasses', 'goggles',
                           'نظارة', 'نظاره', 'نظارات', 'نضارة', 'نضاره', 'نظارة شمسية'],
    'acc.umbrella'     => ['umbrella', 'umbrellas', 'شمسية', 'شمسيه', 'مظلة', 'مظله'],
    'acc.bottle'       => ['bottle', 'flask', 'thermos', 'tumbler',
                           'قنينة', 'قنينه', 'زجاجة', 'زجاجه', 'عبوة', 'ترمس', 'مطارة'],
    'acc.mug'          => ['mug', 'cup', 'كوب', 'فنجان', 'مج'],
    'acc.lunchbox'     => ['lunchbox', 'lunch box', 'علبة طعام', 'علبه طعام'],
    'acc.watchstrap'   => ['strap', 'band', 'سوار ساعة', 'حزام ساعة'],
    'acc.case'         => ['case', 'cover', 'sleeve', 'pouch',
                           'غطاء', 'كفر', 'جراب', 'علبة', 'علبه', 'كيس'],
    'acc.stylus'       => ['stylus', 'applepencil', 'apple pencil', 'قلم لمس', 'قلم الكتروني'],
    'acc.perfume'      => ['perfume', 'عطر', 'عطور', 'برفان'],
    'acc.medicine'     => ['medicine', 'medication', 'inhaler', 'دواء', 'ادوية', 'أدوية', 'بخاخ'],

    // ----------------------------------------------------------------- colors
    'color.black'      => ['black', 'اسود', 'أسود', 'سوداء', 'سودا'],
    'color.white'      => ['white', 'ابيض', 'أبيض', 'بيضاء', 'بيضا'],
    'color.red'        => ['red', 'احمر', 'أحمر', 'حمراء', 'حمرا'],
    // navy is folded in here rather than kept as its own concept, so a search for
    // "blue bag" also finds the one its owner described as navy.
    'color.blue'       => ['blue', 'navy', 'ازرق', 'أزرق', 'زرقاء', 'زرقا', 'كحلي', 'نيلي',
                           'ازرق غامق', 'أزرق غامق'],
    'color.green'      => ['green', 'اخضر', 'أخضر', 'خضراء', 'خضرا'],
    'color.yellow'     => ['yellow', 'اصفر', 'أصفر', 'صفراء', 'صفرا'],
    'color.grey'       => ['grey', 'gray', 'رمادي', 'رماديه', 'سكني'],
    'color.brown'      => ['brown', 'بني', 'بنيه', 'بنية'],
    'color.pink'       => ['pink', 'وردي', 'زهري', 'بينك'],
    'color.purple'     => ['purple', 'violet', 'بنفسجي', 'موف'],
    'color.orange'     => ['orange', 'برتقالي', 'برتقاليه'],
    'color.silver'     => ['silver', 'فضي', 'فضيه', 'سلفر'],
    'color.gold'       => ['gold', 'golden', 'ذهبي', 'ذهبيه', 'دهبي'],
    'color.beige'      => ['beige', 'بيج', 'بيچ'],

    // -------------------------------------------------------------- materials
    'mat.leather'      => ['leather', 'جلد', 'جلدي', 'جلديه', 'جلدية'],
    'mat.plastic'      => ['plastic', 'بلاستيك', 'بلاستيكي'],
    'mat.metal'        => ['metal', 'steel', 'aluminium', 'aluminum',
                           'معدن', 'معدني', 'حديد', 'ستيل', 'المنيوم'],
    'mat.fabric'       => ['fabric', 'cloth', 'canvas', 'cotton',
                           'قماش', 'قماشي', 'قطن', 'كتان'],
    'mat.glass'        => ['glass', 'زجاج', 'زجاجي'],
    'mat.rubber'       => ['rubber', 'silicone', 'مطاط', 'سيليكون'],
    'mat.wood'         => ['wood', 'wooden', 'خشب', 'خشبي'],

    // -------------------------------------------------- descriptive qualifiers
    'qual.small'       => ['small', 'mini', 'tiny', 'صغير', 'صغيرة', 'صغيره', 'ميني'],
    'qual.large'       => ['large', 'big', 'kbeer', 'كبير', 'كبيرة', 'كبيره'],
    'qual.new'         => ['new', 'جديد', 'جديدة', 'جديده'],
    'qual.old'         => ['old', 'used', 'worn', 'قديم', 'قديمة', 'قديمه', 'مستعمل'],
    'qual.smart'       => ['smart', 'ذكي', 'ذكية', 'ذكيه'],
    'qual.broken'      => ['broken', 'cracked', 'damaged', 'مكسور', 'مكسورة', 'مشروخ', 'تالف'],
    'qual.ultra'       => ['ultra', 'pro', 'max', 'plus', 'التر', 'برو', 'ماكس', 'بلس'],
    // 'سلسلة' is deliberately absent here: it also means a necklace chain, and that is
    // the sense people lose. It belongs to jewel.necklace.
    'qual.series'      => ['series', 'model', 'version', 'اصدار', 'إصدار', 'موديل'],

    // ---------------------------------------------------------- campus places
    'place.library'    => ['library', 'libraries', 'مكتبة', 'مكتبه', 'المكتبة', 'المكتبه'],
    'place.cafeteria'  => ['cafeteria', 'canteen', 'cafe', 'كافتيريا', 'الكافتيريا',
                           'كافيتريا', 'الكافيتريا', 'مقصف', 'المقصف', 'كافيه'],
    'place.lab'        => ['lab', 'laboratory', 'مختبر', 'مختبرات', 'معمل'],
    'place.lecturehall'=> ['lecture hall', 'lecturehall', 'classroom', 'class',
                           'قاعة', 'قاعه', 'قاعة محاضرات', 'صف', 'مدرج'],
    'place.gym'        => ['gym', 'gymnasium', 'صالة رياضية', 'صاله رياضيه', 'جيم', 'نادي'],
    'place.parking'    => ['parking', 'carpark', 'موقف', 'مواقف', 'كراج'],
    // 'gate' matches EITHER campus gate, deliberately: it is ambiguous, and a
    // student who types it has not said which one. 'Gate 1' and 'Gate 2' are
    // separate location concepts and are never confused with each other.
    'place.gate'       => ['gate', 'gates', 'entrance', 'بوابة', 'بوابه', 'البوابة',
                           'البوابه', 'بوابات', 'مدخل'],
    'place.mosque'     => ['mosque', 'prayer room', 'مسجد', 'مصلى', 'مصلي'],
    'place.bus'        => ['bus', 'buses', 'shuttle', 'باص', 'باصات', 'الباصات',
                           'حافلة', 'حافله', 'اتوبيس'],
];
