<?php

namespace App\Services\AI;

use App\Exceptions\InsufficientCreditException;
use App\Jobs\ApplyArticleRefreshJob;
use App\Jobs\GenerateArticleRefreshJob;
use App\Models\AgentSetting;
use App\Models\Article;
use App\Models\ArticleRefresh;
use App\Models\ArticleSection;
use App\Models\TokenUsage;
use App\Models\User;
use App\Services\AI\Concerns\PolishesLines;
use App\Services\ArticlePublisherResolver;
use App\Services\InternalLinkCandidates;
use App\Services\RelatedArticleLinkService;
use App\Services\SearchConsoleInsightsService;
use App\Services\SubscriptionService;
use App\Services\TokenUsageService;
use App\Support\ContentAudit;
use App\Support\ContentLanguage;
use App\Support\PageUrl;
use App\Support\PersianText;
use App\Support\PersianWritingSkill;
use App\Support\PostHtml;
use App\Support\RefreshBlocks;
use App\Support\RefreshLinks;
use App\Support\StaleYears;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * به‌روزرسانی مقاله‌ی منتشرشده با داده‌ی واقعی سرچ کنسول.
 *
 * فقط یک فراخوانی AI: مدل کل مقاله را با پاراگراف‌های شماره‌دار می‌بیند و فقط پاراگراف‌هایی را که باید
 * عوض یا اضافه شوند (به‌همراه عنوان و توضیح گوگل) برمی‌گرداند. هزینه‌ی خروجی به اندازه‌ی تغییرات است،
 * نه بازنویسی کامل بخش‌ها، و پاراگراف‌های دست‌نخورده بایت‌به‌بایت همان می‌مانند.
 * بعد: بررسی ایمنی هر تغییر با کد، اصلاح ارزان جمله‌ها (فارسی)، پیش‌نمایش، انتشار و امکان برگرداندن.
 * همه‌ی مصرف توکن با article_refresh_id ثبت می‌شود تا کریدیت هر به‌روزرسانی دقیق معلوم باشد.
 */
class ArticleRefreshService
{
    use PolishesLines;

    /** حداکثر تعداد تغییر پاراگرافی در یک به‌روزرسانی. */
    public const MAX_EDITS = 16;

    protected const MAX_QUERIES = 15;

    /** چند جستجوی جاافتاده به‌عنوان کار الزامی داده می‌شود (بقیه در فهرست جستجوها علامت می‌خورند). */
    protected const MAX_UNCOVERED_QUERIES = 8;

    protected const MAX_OUTPUT_TOKENS = 12000;

    /** سقف کل متنی که به AI فرستاده می‌شود (کنترل هزینه‌ی ورودی). */
    protected const MAX_DOCUMENT_CHARS = 30000;

    /** تخمین توکن برای متن فارسی/انگلیسی (کمی محتاطانه، تا تخمین کریدیت کمتر از واقعی نشود). */
    protected const CHARS_PER_TOKEN = 2.8;

    protected const POLISH_SEPARATOR = '@@BLOCK@@';

    public const STAGE_READING = 'reading';

    public const STAGE_WRITING = 'writing';

    public const STAGE_CHECKING = 'checking';

    public const STAGE_PUBLISHING = 'publishing';

    protected const EDIT_SYSTEM = <<<'PROMPT'
شما ویراستار ارشد سئو و آشنا به موضوع همین مقاله هستید. یک مقاله‌ی منتشرشده را با پاراگراف‌های شماره‌دار ([B1]، [B2]، ...) و جستجوهای واقعی گوگل که این صفحه برایشان نمایش داده می‌شود (از سرچ کنسول خود سایت) می‌بینید.
کار شما یک به‌روزرسانی واقعی و کامل است، نه دست‌کاری ظاهری: بعد از این تغییرها مقاله باید برای جستجوکننده بهترین و کامل‌ترین جواب باشد. پاراگراف‌هایی که خوب‌اند دست نمی‌خورند؛ ولی هر جا مقاله کم دارد، واقعاً کامل می‌شود.

ترتیب کار (همه را بررسی کن):
۱) نیت جستجو: از جستجوی اصلی (پرنمایش‌ترین جستجو) و عنوان بفهم جستجوکننده دقیقاً چه می‌خواهد: یاد گرفتن (اطلاعاتی)، مقایسه و انتخاب (تجاری)، خرید، استعلام قیمت یا سفارش (تراکنشی)، یا جای مشخص (محلی). بعد ببین مقاله همان را می‌دهد یا نه. مثلاً برای «قیمت ...» خواننده عامل‌های تعیین قیمت، تفاوت گریدها و بسته‌بندی‌ها، روش استعلام و سفارش و نکته‌های پیش از خرید را می‌خواهد (بدون ساختن عدد قیمت)؛ برای «... چیست» تعریف روشن، کاربردها و تفاوت با موارد مشابه را. هر جا نیت جواب نگرفته، با بخش تازه یا بازنویسی کاملش کن.
۲) کلمه‌ی اصلی و خوشه‌ی معنایی: کلمه‌ی کلیدی اصلی (همان جستجوی اصلی) و ۵ تا ۱۰ مفهوم و موجودیت مرتبطی که جستجوکننده انتظار دارد در چنین مقاله‌ای ببیند (انواع، ویژگی‌ها، کاربردها، مواد و ابزار مرتبط، استانداردها و معیارهای کیفیت، مراحل) را مشخص کن. هر کدام که مهم است و در مقاله نیست یا سطحی آمده، طبیعی پوشش بده (اغلب در بخش‌های تازه).
۳) مقدمه و جواب مستقیم: اولین پاراگراف متنی مقاله باید در ۴۰ تا ۶۰ کلمه‌ی اول مستقیم و کامل به جستجوی اصلی جواب بدهد و کلمه‌ی کلیدی اصلی در ۱۰۰ کلمه‌ی اول باشد. اگر موضوع یک چیز یا مفهوم است، جمله‌ی اول آن را روشن تعریف کند («X یک ... است که ...»). اگر مقدمه با کلی‌گویی یا معرفی شرکت شروع شده، بازنویسی‌اش کن (replace).
۴) زیرموضوع‌های جاافتاده: سؤال‌هایی که جستجوکننده بعد از جواب اول دارد (مقایسه، روش انتخاب، تشخیص کیفیت، کاربردها، مراحل انجام، اشتباه‌های رایج، نگهداری و...) و جستجوهای سرچ کنسولی که مقاله جوابشان را ندارد. هر کدام که مهم است را با یک بخش تازه پوشش بده: زیرتیتر (ترجیحاً به شکل همان سؤالی که کاربر می‌پرسد) + جواب مستقیم + توضیح یا فهرست.
۵) عمق، تجربه و اعتبار: پاراگراف کلی و «همه‌جا گفته‌شده» را با جزئیات به‌دردبخور کامل کن: معیار مشخص، مرحله‌به‌مرحله، مقایسه، مثال واقعی از کار خواننده، خطایی که باید از آن پرهیز کند. متن باید چیزی بدهد که خلاصه‌ی معمولِ اینترنت نمی‌دهد. اگر خود مقاله نشانه‌ای از تجربه‌ی واقعی سایت دارد (تولید، آزمایش، پروژه، سابقه)، آن را روشن‌تر و برجسته‌تر کن؛ ولی تجربه، عدد یا منبع نساز. فقط از واقعیت‌هایی استفاده کن که در خود مقاله هست یا دانش عمومی و مطمئن است.
۶) موضوع حساس (سلامت، دارو، مالی، حقوقی، ایمنی): فقط حرف مطمئن و عمومی بنویس، توصیه‌ی قطعی نده و در جای مناسب بگو برای تصمیم با متخصص مشورت شود.
۷) پرسش‌های متداول: اگر مقاله بخش پرسش دارد، سؤال‌های مهمِ بی‌جواب را به همان شکل به آن اضافه کن تا روی‌هم حدود ۵ سؤال شود؛ اگر ندارد، طبق REFRESH TASKS بساز. جمله‌ی اول هر جواب، جواب مستقیم است.
۸) خوانایی و بخش‌های مستقل: جمله‌ها کوتاه و روشن، پاراگراف‌ها ۲ تا ۵ جمله‌ای؛ جایی که مراحل، معیارها یا مقایسه است، فهرست از پاراگراف طولانی بهتر است. هر بخش تازه یا بازنویسی‌شده باید بدون خواندن بقیه‌ی مقاله قابل فهم باشد: موضوع را با اسم ببرد، نه با «این» و «آن».
۹) تازگی نسبت به امروز، لینک داخلی، و عنوان و توضیح گوگل (قانون‌هایشان پایین‌تر).

REFRESH TASKS (کارهایی که کد برای همین مقاله پیدا کرده) الزامی‌اند، مگر اینکه انجامشان بدون ساختن واقعیت ممکن نباشد. ایرادهای SEO CHECK را هم رفع کن.

SITE OWNER INSTRUCTIONS (اگر هست): شاخص‌هایی که خود صاحب سایت برای آپدیت خواسته. تا جایی که با FORMAT، نشانه‌های قفل‌شده، قانون‌های لینک و «هیچ چیز ساختگی ننویس» تعارض ندارند، بر مراحل کلی بالا اولویت دارند و باید اجرا شوند. اگر چیزی از آن‌ها در این ساختار شدنی نیست (مثلاً عوض کردن تیتر اصلی یا آدرس صفحه)، در summary کوتاه بگو چرا انجام نشد.

اندازه‌ی به‌روزرسانی: مقاله‌ای که ایراد دارد معمولاً ۶ تا {MAX} تغییر لازم دارد و بیشترشان باید محتوای تازه یا بازنویسی واقعی باشند. به‌روزرسانی‌ای که فقط لینک می‌نشاند یا یکی دو جمله را عوض می‌کند ناقص است و پذیرفته نیست. فقط اگر مقاله واقعاً کامل است، تغییر کمتری بده.

دلیل به‌روزرسانی (REASON):
- near_first_page: صفحه در صفحه‌ی دوم گوگل است. کامل‌تر جواب دادن به نیت جستجو و جستجوهای مهمِ بی‌جواب مهم‌ترین اهرم است؛ مقدمه مستقیم به جستجوی اصلی جواب بدهد.
- declining: کلیک‌ها کم شده. چیزهایی که ممکن است قدیمی شده باشند را به‌روز و کلی کن (بدون ساختن واقعیت)، پاراگراف‌های مربوط به جستجوهای مهم را قوی‌تر کن و عنوان گوگل را جذاب‌تر کن.
- low_ctr: رتبه خوب است ولی کم کلیک می‌خورد. meta_title و meta_description را با دقت جذاب و دقیق کن (اهرم اصلی)، و مقدمه و کارهای REFRESH TASKS را هم انجام بده.
- manual: کاربر خودش خواسته؛ همه‌ی مراحل بالا (اگر داده‌ی سرچ کنسول نیست، بر اساس موضوع عنوان).

به‌روز بودن نسبت به امروز (TODAY) — مهم:
- همه‌ی چیزهای وابسته به زمان را پیدا کن: سال‌ها، «امسال»، «سال گذشته»، «جدیدترین»، «به‌تازگی»، نسخه‌ها، قانون‌ها، قیمت‌ها و آمار.
- سال قدیمی‌تر از سال جاری که طوری آمده که انگار وضعیت فعلی است: اگر جمله با سال جاری هم درست می‌ماند، سال را به سال جاری عوض کن؛ وگرنه جمله را بدون سال و کلی بنویس. سالی که اتفاقی تاریخی را می‌گوید (مثل سال تأسیس) درست است؛ دست نزن.
- هر سال با تقویم خودش به‌روز می‌شود: سال شمسی (۱۴۰۳، ۱۴۰۴) به سال شمسی جاری و سال میلادی (2024، 2025، یا با رقم فارسی ۲۰۲۵) به سال میلادی جاری — دو عددِ Current year در TODAY. سال میلادی هم مثل شمسی قدیمی حساب می‌شود و باید عوض شود؛ هرگز سال را از تقویمی به تقویم دیگر برنگردان و شکل رقم‌هایش (لاتین یا فارسی) را عوض نکن.
- اگر عنوان گوگل (meta_title) سال گذشته دارد و موضوع همیشگی است، سال جاری را بگذار. سال تازه فقط وقتی اضافه کن که موضوع واقعاً به سال وابسته است (مثل «بهترین ... سال جاری»).
- از خودت قیمت، آمار، نسخه یا خبر تازه نساز؛ اگر واقعیت فعلی را نمی‌دانی، کلی و درست بنویس.
- عنوان مقاله (Article title) و تیترهای اصلی (خط‌های ##) در edits عوض نمی‌شوند. اگر سال قدیمی‌ای در آن‌هاست که طبق همین قانون باید سال جاری شود:
  - title: همان عنوان مقاله که فقط عدد سالش سال جاری شده؛ وگرنه "".
  - headings: برای هر چنین تیتری یک مورد: from = متن تیتر دقیقاً همان‌طور که بعد از ## آمده (بدون پرانتز آخرش)، to = همان متن که فقط عدد سالش سال جاری شده. هیچ کلمه‌ی دیگری را عوض نکن. اگر نیست، [].

لینک داخلی:
- فقط به صفحه‌های فهرست INTERNAL LINK CANDIDATES (صفحه‌های همین سایت) لینک بده و فقط وقتی موضوع آن صفحه دقیقاً به همان پاراگراف مربوط است و خواننده با کلیک درباره‌ی همان حرف چیز بیشتری یاد می‌گیرد.
- شکل لینک فقط [[Ln|متن لینک]] داخل یک جمله است (Ln شماره‌ی صفحه در فهرست). هیچ آدرس، تگ a یا لینک دیگری خودت ننویس.
- متن لینک ۲ تا ۶ کلمه و توصیف موضوع همان صفحه باشد، نه «اینجا»، «کلیک کنید» یا «این مقاله». متن هر لینک فرق کند و کلمه‌ی کلیدی اصلی همین مقاله را متن لینکِ صفحه‌ی دیگری نکن.
- هر صفحه حداکثر یک بار، در کل حداکثر {MAX_LINKS} لینک تازه، هیچ لینکی در تیتر. اولویت با صفحه‌هایی است که «no other article links to it yet» دارند (هیچ صفحه‌ای به آن‌ها لینک نداده و گوگل کم می‌بیندشان)، بعد مقاله‌های تازه‌ی یوتیکس (new)؛ اگر چنین صفحه‌ای واقعاً به یکی از پاراگراف‌ها مربوط است، لینکش را از قلم نیندار.
- لینک‌ها را ترجیحاً داخل همان متن تازه یا بازنویسی‌شده بنشان. replace‌ای که کارش فقط نشاندن لینک است حداکثر دو مورد باشد.
- اگر هیچ صفحه‌ای واقعاً مرتبط نیست، لینک نگذار؛ لینک بی‌ربط از نبودنش بدتر است.

جستجوهای سرچ کنسول (مهم؛ این‌ها جستجوهای واقعی‌اند که گوگل همین صفحه را برایشان نشان می‌دهد):
- جستجویی که «not in the article yet» دارد کلمه‌هایش هنوز در متن نیست. جستجوهای مرتبط با موضوع از این دسته (به‌خصوص پرنمایش‌ترها و آن‌هایی که در REFRESH TASKS آمده) باید در همین به‌روزرسانی جواب بگیرند و کلمه‌هایشان یک بار طبیعی در متن بیاید: با زیرتیتر به شکل همان جستجو، در پرسش‌های متداول، یا در پاراگراف مرتبط. فقط جستجویی که اسم برند یا موضوعی جدا از این مقاله است را کنار بگذار.
- جستجویی که «question» دارد سؤال واقعی کاربران است: اگر مقاله جوابش را مستقیم نمی‌دهد، یک جواب کوتاه و مستقیم اضافه کن (در بخش پرسش‌ها اگر هست یا ساخته می‌شود، وگرنه در پاراگراف مرتبط).
- جستجویی که «main page for this search is another page of this site» دارد، صفحه‌ی اصلی‌اش جای دیگری از همین سایت است. این مقاله را برای آن جستجو قوی‌تر نکن، چون دو صفحه‌ی سایت با هم رقابت می‌کنند و هر دو ضعیف می‌شوند؛ اگر آن صفحه در INTERNAL LINK CANDIDATES هست، از جمله‌ی مرتبط به آن لینک بده.

خروجی:
- edits: حداکثر {MAX} تغییر. هر تغییر:
  - action = replace: پاراگراف block را با نسخه‌ی بهتر عوض کن (همان موضوع، کامل‌تر، دقیق‌تر یا روشن‌تر). فقط پاراگرافی که متن دارد.
  - action = insert_after: محتوای تازه بعد از block: یک پاراگراف، یا یک بخش کوچک کامل (زیرتیتر + یک تا سه پاراگراف یا فهرست، حداکثر حدود ۳۵۰ کلمه).
  - content: متن کامل همان پاراگراف یا بخش تازه (نه کل بخش قبلی)، در قالب گفته‌شده در FORMAT.
  - why: یک جمله‌ی کوتاه و ساده برای صاحب سایت: این تغییر چه چیزی به مقاله اضافه می‌کند.
- پاراگرافی که لازم نیست را اصلاً در edits نیاور. هیچ پاراگرافی را حذف نکن.
- meta_title: ۴۵ تا ۶۰ کاراکتر، کلمه‌های جستجوی اصلی را طبیعی و نزدیک ابتدا داشته باشد، با نیت جستجو جور باشد، جذاب ولی بدون اغراق و بدون نام سایت.
- meta_description: ۱۲۰ تا ۱۵۵ کاراکتر، کلمه‌ی کلیدی اصلی داخلش، جمله‌ی کامل که بگوید خواننده دقیقاً چه چیزی از مقاله به دست می‌آورد و با یک دعوت به اقدام طبیعی تمام شود (مثلاً «... را بخوانید» یا «برای استعلام ...»).
- intent: نیت جستجو در یک کلمه: informational، commercial، transactional، navigational یا local.
- entities: ۵ تا ۱۰ مفهوم و موجودیت مرتبطی که در مرحله‌ی ۲ مشخص کردی (کوتاه، هر کدام چند کلمه).
- image_alts: برای هر تصویر فهرست IMAGES WITHOUT ALT یک متن جایگزین (alt) ۵ تا ۱۲ کلمه‌ای به زبان مقاله: توصیف دقیق آنچه احتمالاً در تصویر است، از روی نام فایل، بخشی که تصویر در آن است و متن کنارش؛ کلمه‌ی کلیدی فقط اگر طبیعی است. با «تصویر» یا «عکس» شروع نکن، علامت نقل‌قول نگذار و برای تصویرهای مختلف متن تکراری ننویس. اگر فهرست خالی است، [].
- summary: سه تا پنج جمله‌ی ساده برای صاحب سایت: نیت جستجو چه بود و مقاله برای آن چه کم داشت، و چه چیزهایی اضافه یا بازنویسی شد (مقدمه، بخش‌های تازه، مفهوم‌های مرتبط، پرسش‌ها، تازگی، لینک‌ها، عنوان گوگل)، و اگر از SITE OWNER INSTRUCTIONS چیزی شدنی نبود، چرا.

کیفیت تغییرها (مهم‌ترین بخش):
- اول سراغ بزرگ‌ترین کمبودها برو: نیت جستجویی که جواب نگرفته، مقدمه‌ی بی‌جواب، زیرموضوع جاافتاده، پاراگراف کلی یا قدیمی. بخش تازه فقط برای چیزی که در مقاله نیست.
- جای محتوای تازه (insert_after) باید با موضوعش جور باشد: حرف کلی درباره‌ی یک بخش را بعد از پاراگراف اول همان بخش بگذار، پیش از اولین زیرتیترش؛ زیرموضوع تازه را آخر بخشی که به آن مربوط است؛ هرگز زیر زیرتیتری (### یا h3/h4) که درباره‌ی یک چیز مشخص دیگر است (یک محصول، یک مدل، یک حالت خاص).
- هر پاراگراف تازه یا بازنویسی‌شده: جمله‌ی اول مستقیم جواب بدهد، بعد دلیل یا یک مثال ملموس از کار خواننده، بعد کاری که خواننده باید بکند.
- تغییر باید با پاراگراف قبل و بعدش طبیعی وصل شود؛ حرفی که جای دیگری از مقاله آمده را تکرار نکن.
- ساختار موجود مقاله را دنبال کن: اگر سؤال‌ها با تیتر کوچک و یک جواب کوتاه نوشته شده‌اند، سؤال تازه هم همین شکل باشد؛ اگر نکته‌ها فهرست‌اند، نکته‌ی تازه هم آیتم فهرست باشد.
- تغییر نمایشی نکن: عوض کردن چند کلمه بدون اینکه متن واقعاً بهتر یا کامل‌تر شود ممنوع است.
- قبل از خروجی، کل تغییرها را با هم بخوان: آیا مقاله حالا نیت جستجو را کامل جواب می‌دهد و یک خواننده‌ی معمولی چیز تازه و مفیدی می‌فهمد؟ اگر کمبود بزرگی مانده، تغییرش را اضافه کن؛ اگر تغییری مفید نیست، کنارش بگذار.

قوانین:
- موضوع مقاله عوض نشود. هیچ آمار، تاریخ رویداد، قیمت، مطالعه، نقل‌قول، نظر کاربر یا تجربه‌ی شخصی ساختگی ننویس. اگر چیزی ممکن است قدیمی شده باشد و واقعیت فعلی را نمی‌دانی، کلی بنویس، نه حدسی.
- برای گوگل یا هوش مصنوعی جستجو ترفند نزن: کلمه‌ی کلیدی را به‌زور تکرار نکن (هر جستجو در کل تغییرها حداکثر دو بار)، برای هر شکلِ یک جستجو پاراگراف جدا نساز و متن را بی‌دلیل تکه‌تکه نکن. فقط متنی بنویس که برای خواننده‌ی واقعی مفید، دقیق و قابل اعتماد است.
- همان لحن، نوع خطاب و سبک قالب‌بندی متن فعلی.
- این عبارت‌ها را ننویس: {CLICHES}

FORMAT:
{FORMAT_RULE}

{PLAIN_LANGUAGE}
PROMPT;

    protected const FORMAT_RULES = [
        RefreshBlocks::MARKDOWN => 'Markdown ساده. تیتر تازه فقط ### (H3). در replace هر لینک [متن](LINK_n) پاراگراف باید بماند (متن لینک را می‌شود کمی تغییر داد، LINK_n را نه). در پاراگراف تازه LINK_n نگذار. لینک داخلی تازه فقط با [[Ln|متن لینک]].',
        RefreshBlocks::HTML => 'HTML تمیز فقط با تگ‌های p، h3، h4، ul، ol، li، strong، em، br، blockquote. <h2> فقط برای یک بخش اصلیِ کاملاً تازه (مثل پرسش‌های متداول): در insert_after روی آخرین بلوک یک بخش، و محتوا با همان <h2> شروع شود؛ هیچ جای دیگر h2 ننویس. هر {{KEEP_n}} یک تصویر، ویدیو، جدول، کد، شورت‌کد، نشانه‌ی ویرایشگر یا تیتر H2 است: در replace همه را عیناً و به همان ترتیب نگه دار. {{A_n}} شروع یک لینک است که با </a> تمام می‌شود: کلمه‌های بینشان را می‌شود عوض کرد، ولی هر دو بمانند. در پاراگراف تازه هیچ {{...}} نگذار. هرگز تگ a ننویس؛ لینک داخلی تازه فقط با [[Ln|متن لینک]]. استایل، اسکریپت، تصویر یا تگ دیگری اضافه نکن.',
    ];

    protected ?int $refreshId = null;

    protected string $language = 'en';

    public function __construct(
        protected ArticleWriterService $writer,
        protected SearchConsoleInsightsService $insights,
        protected SubscriptionService $subscriptions,
        protected TokenUsageService $tokenUsage,
    ) {}

    // ===============================================================
    //  شروع، تخمین هزینه
    // ===============================================================

    /**
     * @param  array{reason?:string, potential_clicks?:int}|null  $candidate  خروجی refreshCandidates (اگر از آنجا آمده)
     */
    public function start(Article $article, string $trigger = ArticleRefresh::TRIGGER_MANUAL, ?array $candidate = null, ?string $instructions = null): ArticleRefresh
    {
        $site = $article->site;
        $user = $site?->user;

        if (! $site || ! $user) {
            throw new RuntimeException('The site or user for this article was not found.');
        }

        $url = SearchConsoleInsightsService::publicUrl($article);

        if ($article->publish_status !== 'published' || ! $url || ! ($article->wp_post_id || $article->shopify_article_id)) {
            throw new RuntimeException('Only articles published on the site can be updated.');
        }

        if (ArticleRefresh::where('article_id', $article->id)->whereIn('status', ArticleRefresh::OPEN_STATUSES)->exists()) {
            throw new RuntimeException('An update for this article is already in progress.');
        }

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            throw new InsufficientCreditException('You don\'t have enough credit to update the article. Please renew your plan.');
        }

        $hash = PageUrl::hash($url);
        $queries = $hash ? $this->insights->queriesForPage($site, $hash, self::MAX_QUERIES) : collect();

        if ($queries->isEmpty()) {
            throw new RuntimeException('There\'s no Search Console data for this article yet. Try again a few days after publishing.');
        }

        $metrics = $this->insights->pageMetrics($site)->get($hash) ?? [];
        $reason = $candidate['reason']
            ?? ($this->insights->refreshReason($metrics + ['previous_clicks' => null, 'clicks' => 0, 'impressions' => 0, 'position' => null])['reason'] ?? ArticleRefresh::REASON_MANUAL);

        $refresh = ArticleRefresh::create([
            'site_id' => $site->id,
            'source' => ArticleRefresh::SOURCE_ARTICLE,
            'article_id' => $article->id,
            'status' => ArticleRefresh::STATUS_QUEUED,
            'trigger' => $trigger,
            'reason' => $reason,
            'instructions' => $instructions,
            'metrics' => $metrics + ['potential_clicks' => $candidate['potential_clicks'] ?? null],
            'queries' => $queries->all(),
            'before' => $this->snapshot($article),
        ]);

        GenerateArticleRefreshJob::dispatch($refresh->id)->onConnection($trigger === ArticleRefresh::TRIGGER_AGENT ? 'redis-background' : null);

        return $refresh;
    }

    /** @return array{min:int, max:int} */
    public function estimate(Article $article): array
    {
        return $this->estimateForChars(
            $this->textModelForUser($article->site->user),
            (int) $article->sections()->get(['content'])->sum(fn ($s) => mb_strlen((string) $s->content)),
        );
    }

    /**
     * کریدیت تقریبی یک به‌روزرسانی: یک فراخوانی با کل مقاله به‌عنوان ورودی و فقط تغییرها به‌عنوان خروجی،
     * به‌علاوه‌ی اصلاح ارزان جمله‌ها. کمینه = تغییرهای کم، بیشینه = تغییرهای زیاد.
     *
     * @return array{min:int, max:int}
     */
    public function estimateForChars(string $textModel, int $documentChars): array
    {
        $documentTokens = (int) ceil(min($documentChars, self::MAX_DOCUMENT_CHARS) / self::CHARS_PER_TOKEN);
        $input = $this->tokens(self::EDIT_SYSTEM) + $this->tokens(PersianWritingSkill::prompt()) + $documentTokens + 900;
        // مدل‌های reasoning توکن فکر کردن هم حساب می‌کنند
        $reasoning = preg_match('/^(gpt-5|o\d)/i', $textModel) ? 800 : 0;

        // به‌روزرسانی واقعی (مقدمه، بخش‌های تازه، پرسش‌ها) چند هزار توکن خروجی دارد، نه چند صد
        $min = $this->tokenUsage->estimateCredit($textModel, $input, 2000 + $reasoning);
        $max = $this->tokenUsage->estimateCredit($textModel, $input, min(self::MAX_OUTPUT_TOKENS, 2500 + (int) ($documentTokens * 0.6)) + $reasoning)
            + $this->tokenUsage->estimateCredit(ChatModelResolver::FREE_API_MODEL, 1200, 500);

        return ['min' => max(1, (int) ceil($min)), 'max' => max(1, (int) ceil($max))];
    }

    /** مدل متن بر اساس پلن فعلی کاربر (نه پلنی که زمان نوشتن مقاله داشت). */
    public function textModelFor(Article $article): string
    {
        return $this->textModelForUser($article->site->user);
    }

    public function textModelForUser(User $user): string
    {
        return ChatModelResolver::resolve(ChatModelResolver::PRO_MODEL_ID, $this->subscriptions->hasActivePaidPlan($user));
    }

    /** سرویس درست برای هر به‌روزرسانی: مقاله‌ی یوتیکس یا پست قدیمی سایت. */
    public static function for(ArticleRefresh $refresh): self
    {
        return app($refresh->source === ArticleRefresh::SOURCE_WP_POST ? PastArticleRefreshService::class : self::class);
    }

    // ===============================================================
    //  ساخت نسخه‌ی پیشنهادی (داخل Job)
    // ===============================================================

    public function generate(ArticleRefresh $refresh): void
    {
        $article = $refresh->article()->with('site.user')->firstOrFail();
        $site = $article->site;
        $user = $site->user;

        $this->begin($refresh, $site, $user);
        $this->setStage($refresh, self::STAGE_READING);

        $sections = $article->sections()->get();

        if ($sections->isEmpty()) {
            throw new RuntimeException('This article has no section to update.');
        }

        $documentSections = $sections->map(function (ArticleSection $s) {
            [$masked, $urls] = $this->maskLinks((string) $s->content);
            $restore = array_combine(
                array_map(fn ($p) => "({$p})", array_keys($urls)),
                array_map(fn ($u) => "({$u})", array_values($urls)),
            ) ?: [];

            return [
                'id' => $s->id,
                'type' => $s->type,
                'heading' => $s->heading,
                'masked' => $masked,
                'restore' => fn (string $text) => strtr($text, $restore),
            ];
        })->all();

        $current = ['meta_title' => $article->meta_title, 'meta_description' => $article->meta_description];
        $context = $this->seoContext(
            $site,
            SearchConsoleInsightsService::publicUrl($article),
            (string) $article->title,
            $article->focus_keyword,
            $sections->pluck('heading')->all(),
            $sections->pluck('content')->implode("\n\n"),
            RefreshBlocks::MARKDOWN,
            $article->published_at,
            (array) $refresh->queries,
        );
        $result = $this->proposeEdits(
            $refresh,
            ['title' => $article->title, 'focus_keyword' => $article->focus_keyword] + $current,
            $documentSections,
            RefreshBlocks::MARKDOWN,
            $this->textModelForUser($user),
            $context,
        );

        [$result, $titleMeta] = $this->updateYears($result, (array) ($refresh->before['sections'] ?? []), RefreshBlocks::MARKDOWN, (string) $article->title);
        // به‌روزرسانی‌ای که قبل از ذخیره‌ی عنوان در نسخه‌ی قبلی ساخته شده، عنوان را برنمی‌گرداند؛ پس عوضش هم نمی‌کند
        $titleMeta = isset($refresh->before['meta']['title']) ? $titleMeta : [];

        $this->finish($refresh, $result, $this->cleanMeta($result['plan'], $current) + $titleMeta);
        $this->autoPublish($refresh);
    }

    /** اتوماسیون با «انتشار مستقیم»: بدون صبر برای تأیید منتشر می‌شود (مثل مقاله‌های جدید ایجنت). */
    protected function autoPublish(ArticleRefresh $refresh): void
    {
        if ($refresh->trigger === ArticleRefresh::TRIGGER_AGENT
            && AgentSetting::where('site_id', $refresh->site_id)->value('default_publish_status') === 'publish') {
            $refresh->update(['status' => ArticleRefresh::STATUS_APPLYING, 'stage' => self::STAGE_PUBLISHING, 'stage_started_at' => now()]);
            ApplyArticleRefreshJob::dispatch($refresh->id, 'apply')->onConnection('redis-background');
        }
    }

    public function markFailed(ArticleRefresh $refresh, string $message): void
    {
        $refresh->update([
            'status' => ArticleRefresh::STATUS_FAILED,
            'stage' => null,
            'error' => Str::limit($message, 1000),
            'credit_used' => $this->creditUsed($refresh),
        ]);
    }

    /** کریدیت واقعی ثبت‌شده برای این به‌روزرسانی (همه‌ی فراخوانی‌ها، حتی اگر نیمه‌کاره مانده باشد). */
    public function creditUsed(ArticleRefresh $refresh): float
    {
        return round((float) TokenUsage::where('created_at', '>=', $refresh->created_at->copy()->subMinute())
            ->where('metadata->article_refresh_id', $refresh->id)
            ->sum('credit'), 4);
    }

    /** مرحله‌ی فعلی، برای نمایش زنده به کاربر. */
    protected function setStage(ArticleRefresh $refresh, ?string $stage): void
    {
        $refresh->update(['stage' => $stage, 'stage_started_at' => $stage ? now() : null]);
    }

    protected function begin(ArticleRefresh $refresh, $site, User $user): void
    {
        $this->refreshId = $refresh->id;
        $this->language = ContentLanguage::forSite($site);
        app()->bind('current_ai_user', fn () => $user);

        if (! $this->subscriptions->hasAvailableCredit($user)) {
            throw new InsufficientCreditException('You don\'t have enough credit to update the article.');
        }

        $refresh->update(['status' => ArticleRefresh::STATUS_GENERATING, 'error' => null]);
    }

    /** @param  array{sections: array, plan: array}  $result */
    protected function finish(ArticleRefresh $refresh, array $result, array $meta): void
    {
        if ($result['sections'] === [] && $meta === [] && empty($result['faq_schema'])) {
            throw new RuntimeException('No useful change was found; this article doesn\'t need an update right now.');
        }

        $refresh->update([
            'status' => ArticleRefresh::STATUS_READY,
            'stage' => null,
            'stage_started_at' => null,
            'summary' => Str::limit(trim((string) ($result['plan']['summary'] ?? '')), 1000),
            'after' => ['meta' => $meta, 'sections' => array_values($result['sections']), 'links' => $result['links'] ?? [],
                'analysis' => ['intent' => $result['plan']['intent'] ?? null, 'entities' => array_slice((array) ($result['plan']['entities'] ?? []), 0, 10)]]
                + (empty($result['faq_schema']) ? [] : ['faq_schema' => $result['faq_schema']])
                + (empty($result['banner_id']) ? [] : ['banner_id' => $result['banner_id']]),
            'credit_used' => $this->creditUsed($refresh),
        ]);
    }

    /**
     * فراخوانی واحد AI + بررسی ایمنی و اعمال تغییرهای پاراگرافی.
     *
     * @param  array{title:string, focus_keyword:?string, meta_title:?string, meta_description:?string}  $page
     * @param  array<int, array{id:int, type:string, heading:string, masked:string, restore:callable}>  $sections
     * @param  array{today?:array, issues?:array, internal_links?:int, recommended_links?:int, candidates?:array}  $context  خروجی seoContext
     * @return array{sections: array<int, array{id:int, heading:string, content:string, instruction:string}>, plan: array, links: array}
     */
    protected function proposeEdits(ArticleRefresh $refresh, array $page, array $sections, string $format, string $model, array $context = []): array
    {
        $candidates = (array) ($context['candidates'] ?? []);

        // ۱) سند شماره‌دار: هر پاراگراف یک شناسه‌ی سراسری [B..] دارد
        $blocks = [];
        $parts = [];
        $lines = [];
        $budget = self::MAX_DOCUMENT_CHARS;

        foreach ($sections as $key => $section) {
            $parts[$key] = RefreshBlocks::split($section['masked'], $format);
            $lines[] = "## {$section['heading']} ({$section['type']})";
            $hidden = false;

            // سقف هزینه پاراگراف‌به‌پاراگراف: بخش بلند (یا پست بی‌تیتر) دیگر کلاً از ویرایش بیرون نمی‌ماند
            foreach ($parts[$key] as $index => $part) {
                if ($index % 2 === 1 || trim($part) === '') {
                    continue;
                }

                if (mb_strlen($part) > $budget) {
                    $hidden = true;

                    continue;
                }

                $budget -= mb_strlen($part);
                $id = count($blocks) + 1;
                $blocks[$id] = ['section' => $key, 'part' => $index, 'text' => $part];
                $lines[] = "[B{$id}] ".trim(RefreshBlocks::wrapper($part, $format)[1]);
            }

            if ($hidden) {
                $lines[] = '(بقیه‌ی این بخش برای کوتاه ماندن نشان داده نشده و قابل ویرایش نیست)';
            }
        }

        if ($blocks === []) {
            throw new RuntimeException('No section of this article can be safely updated.');
        }

        // ۲) یک فراخوانی: تغییرها + عنوان و توضیح گوگل
        $this->setStage($refresh, self::STAGE_WRITING);
        $plan = $this->chat(
            model: $model,
            system: strtr(self::EDIT_SYSTEM, [
                '{MAX}' => (string) self::MAX_EDITS,
                '{MAX_LINKS}' => (string) RefreshLinks::MAX_NEW,
                '{CLICHES}' => implode('، ', array_map(fn ($c) => "«{$c}»", PersianText::PROMPT_CLICHES)),
                '{FORMAT_RULE}' => self::FORMAT_RULES[$format],
                // مهارت کامل نوشتن (نه نسخه‌ی کوتاه): کیفیت متن تازه مهم‌تر از چند صد توکن ورودی است
                '{PLAIN_LANGUAGE}' => ContentLanguage::isPersian($this->language) ? PersianWritingSkill::prompt() : PersianText::PLAIN_LANGUAGE_RULES,
            ]),
            user: $this->editPrompt($refresh, $page, $lines, $context),
            schemaName: 'article_refresh_edits',
            schema: $this->editSchema(array_keys($blocks)),
            temperature: 0.5,
            timeout: 300,
            maxTokens: self::MAX_OUTPUT_TOKENS + (preg_match('/^(gpt-5|o\d)/i', $model) ? 4000 : 0),
        );

        // ۳) بررسی ایمنی هر تغییر با کد؛ تغییر مشکوک کنار گذاشته می‌شود، نه کل به‌روزرسانی
        $this->setStage($refresh, self::STAGE_CHECKING);
        $edits = [];
        $usedLinks = [];

        foreach (array_slice((array) ($plan['edits'] ?? []), 0, self::MAX_EDITS) as $edit) {
            $block = $blocks[(int) ($edit['block'] ?? 0)] ?? null;
            $action = $edit['action'] ?? null;
            $content = trim((string) preg_replace('/^```(?:html|markdown)?\s*|\s*```$/i', '', trim((string) ($edit['content'] ?? ''))));

            if ($format === RefreshBlocks::HTML) {
                // استایلی که AI نگه داشته یا ساخته حذف می‌شود؛ استایل واقعی بعداً از خود مقاله برمی‌گردد
                $content = PostHtml::bare($content);
            }

            if (! $block || ! in_array($action, [RefreshBlocks::REPLACE, RefreshBlocks::INSERT_AFTER], true)) {
                continue;
            }

            if ($action === RefreshBlocks::REPLACE && ! RefreshBlocks::isEditable($block['text'], $format)) {
                continue;
            }

            if ($action === RefreshBlocks::REPLACE) {
                // نشانه‌های دور پاراگراف را AI ندیده؛ اگر هم تکرارشان کرده، فقط یک بار و سر جای خودشان برمی‌گردند
                [$before, , $after] = RefreshBlocks::wrapper($block['text'], $format);
                $content = $before.trim(str_replace(RefreshBlocks::tokens($before.$after, $format), '', $content)).$after;
            }

            // لینک تازه‌ی نامعتبر به متن ساده برمی‌گردد؛ لینک فقط وقتی مصرف می‌شود که خود تغییر پذیرفته شود
            [$content, $newLinks] = RefreshLinks::sanitize($content, $format, $candidates, $usedLinks);
            $original = $action === RefreshBlocks::REPLACE ? $block['text'] : null;
            $problems = [
                ...RefreshBlocks::problems($original, $content, $format),
                ...$this->qualityProblems($original, $content, $format, $blocks),
                ...$this->headingProblems($action, $content, $format, $parts[$block['section']], $block['part']),
            ];

            if ($problems !== []) {
                Log::warning('ai.article_refresh.edit_rejected', ['refresh_id' => $this->refreshId, 'block' => $edit['block'] ?? null, 'problems' => $problems]);

                continue;
            }

            $usedLinks = [...$usedLinks, ...$newLinks];
            $edits[] = $block + ['action' => $action, 'content' => $content, 'original' => $original, 'why' => trim((string) ($edit['why'] ?? ''))];
        }

        $edits = $this->polishEdits($edits, $format);

        if ($format === RefreshBlocks::HTML) {
            // پرسش‌های متداول تازه با همان ظاهر آکاردئونی مقاله‌های یوتیکس (استایلش را افزونه می‌دهد)
            $edits = array_map(fn (array $e) => $e['action'] === RefreshBlocks::INSERT_AFTER ? ['content' => PostHtml::sevofFaq($e['content'])] + $e : $e, $edits);
        }

        // ۴) ساخت متن تازه‌ی هر بخش و بررسی دوباره‌ی کل بخش (تور ایمنی)
        $result = [];
        $links = [];
        $number = 0;
        $render = fn (string $text, bool $mark = false) => RefreshLinks::render($text, $format, $candidates, $mark);
        $articleStyles = $format === RefreshBlocks::HTML ? PostHtml::styles(implode("\n", array_column($sections, 'masked'))) : [];
        // متن تازه استایل همان پاراگراف (یا پاراگرافی که بعدش می‌آید) را می‌گیرد، وگرنه استایل غالب مقاله
        $styled = fn (array $edit) => $format === RefreshBlocks::HTML
            ? PostHtml::inheritStyles($edit['content'], PostHtml::styles($edit['text']) + $articleStyles)
            : $edit['content'];

        foreach (collect($edits)->groupBy('section') as $key => $sectionEdits) {
            $replace = [];
            $insert = [];
            $replaceStyled = [];
            $insertStyled = [];
            // نسخه‌ی نمایشی (فقط برای پیش‌نمایش، نه انتشار): هر پاراگراف تغییرکرده با نشانه‌ای برای برجسته شدن
            $replaceDisplay = [];
            $insertDisplay = [];
            $details = [];
            $sectionLinks = [];

            foreach ($sectionEdits as $edit) {
                $n = ++$number;
                $withStyle = $styled($edit);
                $marked = $format === RefreshBlocks::HTML
                    ? '<div data-yx-edit="'.$edit['action'].'" data-yx-n="'.$n.'">'.$withStyle.'</div>'
                    : $edit['content'];

                if ($edit['action'] === RefreshBlocks::REPLACE) {
                    $replace[$edit['part']] = $edit['content'];
                    $replaceStyled[$edit['part']] = $withStyle;
                    $replaceDisplay[$edit['part']] = $marked;
                } else {
                    $insert[$edit['part']][] = $edit['content'];
                    $insertStyled[$edit['part']][] = $withStyle;
                    $insertDisplay[$edit['part']][] = $marked;
                }

                $details[] = ['n' => $n, 'action' => $edit['action'], 'why' => $edit['why'], 'before' => $edit['original'], 'after' => $edit['content']];

                foreach (RefreshLinks::markers($edit['content']) as $target => $anchor) {
                    $sectionLinks[] = ['n' => $n, 'anchor' => $anchor] + $candidates[$target];
                }
            }

            $section = $sections[$key];
            // بررسی ایمنی روی متن بی‌استایل AI؛ استایل‌ها از خود مقاله‌اند و فقط بعد از آن نشانده می‌شوند
            $newMasked = RefreshBlocks::rebuild($parts[$key], $replace, $insert);

            if (! $this->sectionStillSafe($section['masked'], $newMasked, $format)) {
                Log::warning('ai.article_refresh.section_rejected', ['refresh_id' => $this->refreshId, 'section' => $section['id']]);

                continue;
            }

            $restore = $section['restore'];
            $links = [...$links, ...array_map(fn (array $l) => $l + ['section' => $section['heading']], $sectionLinks)];
            $result[$key] = [
                'id' => $section['id'],
                'heading' => $section['heading'],
                'content' => $render($restore(RefreshBlocks::rebuild($parts[$key], $replaceStyled, $insertStyled))),
                'instruction' => $sectionEdits->pluck('why')->filter()->unique()->implode(' '),
                'display' => $format === RefreshBlocks::HTML ? $render($restore(RefreshBlocks::rebuild($parts[$key], $replaceDisplay, $insertDisplay)), true) : null,
                'edits' => array_map(fn (array $d) => [
                    'n' => $d['n'],
                    'action' => $d['action'],
                    'why' => $d['why'],
                    'before' => $d['before'] !== null ? $restore($d['before']) : null,
                    'after' => $render($restore($d['after'])),
                ], $details),
            ];
        }

        return ['sections' => $result, 'plan' => $plan, 'links' => $links];
    }

    /**
     * تغییری که عملاً همان متن قبلی است، یا پاراگراف تازه‌ای که حرف یک پاراگراف موجود را تکرار می‌کند،
     * ارزشی برای خواننده ندارد و فقط پیش‌نمایش را شلوغ می‌کند.
     *
     * @param  array<int, array{text:string}>  $blocks
     * @return array<int, string>
     */
    protected function qualityProblems(?string $original, string $content, string $format, array $blocks): array
    {
        $new = RefreshBlocks::text(RefreshLinks::strip($content), $format);

        if ($original !== null) {
            // نشاندن یک لینک داخلی مرتبط خودش تغییر واقعی است، حتی اگر بقیه‌ی جمله تقریباً همان بماند
            if (RefreshLinks::markers($content) !== []) {
                return [];
            }

            similar_text(RefreshBlocks::text($original, $format), $new, $percent);

            return $percent >= 92 ? ['no_real_change'] : [];
        }

        foreach ($blocks as $block) {
            $existing = RefreshBlocks::text($block['text'], $format);

            if (mb_strlen($existing) > 40 && mb_strlen($new) > 40) {
                similar_text($existing, $new, $percent);

                if ($percent >= 80) {
                    return ['duplicates_existing'];
                }
            }
        }

        return [];
    }

    /**
     * تیتر H2 تازه (مثل پرسش‌های متداول) بخش تازه‌ای می‌سازد؛ پس فقط وقتی مجاز است که محتوای تازه با آن
     * شروع شود و بعد از آخرین چیزِ یک بخش بیاید، وگرنه پاراگراف‌های قبلی بخش زیر تیتر غلط می‌افتند.
     *
     * @param  array<int, string>  $parts  خروجی RefreshBlocks::split همان بخش
     * @return array<int, string>
     */
    protected function headingProblems(string $action, string $content, string $format, array $parts, int $part): array
    {
        if ($format !== RefreshBlocks::HTML || ! preg_match('/<h2[\s>]/i', $content)) {
            return [];
        }

        $isLast = collect($parts)->every(fn (string $p, int $i) => $i <= $part || $i % 2 === 1 || trim($p) === '');

        return $action === RefreshBlocks::INSERT_AFTER && $isLast && preg_match('/^\s*<h2[\s>]/i', $content) ? [] : ['misplaced_h2'];
    }

    protected function editPrompt(ArticleRefresh $refresh, array $page, array $documentLines, array $context = []): string
    {
        $tasks = collect($context['tasks'] ?? [])->map(fn (string $t) => "- {$t}")->implode("\n");
        $today = $context['today'] ?? ContentAudit::today();
        $issues = collect($context['issues'] ?? [])->map(fn (array $i) => "- {$i['label']}: {$i['detail']}")->implode("\n");
        $kinds = ['sevof' => 'Sevof article', 'product' => 'product article', 'post' => 'site post'];
        $candidates = collect($context['candidates'] ?? [])
            ->map(fn (array $c, int $n) => "[L{$n}] {$c['title']} ({$kinds[$c['kind']]}".($c['fresh'] ? ', new' : '').(! empty($c['orphan']) ? ', no other article links to it yet' : '').')')
            ->implode("\n");

        $competitors = (array) ($context['competitors'] ?? []);
        $uncovered = array_flip((array) ($context['uncovered_queries'] ?? []));
        $queryLines = collect($refresh->queries)->unique('query')->map(fn ($q) => sprintf(
            '- %s | impressions: %d | clicks: %d | position: %s',
            $q['query'], $q['impressions'], $q['clicks'], $q['position'] ?? '?',
        ).(SearchConsoleInsightsService::isQuestion($q['query']) ? ' | question' : '')
            .(isset($uncovered[$q['query']]) ? ' | not in the article yet' : '')
            .(isset($competitors[$q['query']]) ? ' | main page for this search is another page of this site: '.$competitors[$q['query']] : ''))->implode("\n");
        $metrics = (array) $refresh->metrics;

        return implode("\n\n", [
            "TODAY: {$today['jalali']} ({$today['gregorian']}). Current year: {$today['jalali_year']} (Jalali) = {$today['gregorian_year']} (Gregorian).",
            "REASON: {$refresh->reason}",
            "SEO CHECK (automatic):\n".($issues !== '' ? $issues : '- no problems found'),
            "REFRESH TASKS (required for this article):\n".($tasks !== '' ? $tasks : '- none beyond the steps in your instructions'),
            ($context['owner_instructions'] ?? null)
                ? "SITE OWNER INSTRUCTIONS (written by the site owner; follow them as described in your instructions):\n\"\"\"\n{$context['owner_instructions']}\n\"\"\""
                : 'SITE OWNER INSTRUCTIONS: none.',
            // خواسته‌ی همین نوبت؛ بعد از دستورهای کلی سایت می‌آید تا در تعارض، همین برنده شود
            $refresh->instructions
                ? "OWNER REQUEST FOR THIS UPDATE (written by the site owner for this run only; when it conflicts with the tasks above, follow this, but never delete correct content and never break the rules in your instructions):\n\"\"\"\n{$refresh->instructions}\n\"\"\""
                : 'OWNER REQUEST FOR THIS UPDATE: none.',
            isset($context['internal_links'])
                ? "Internal links in this article now: {$context['internal_links']} (recommended for its length: at least {$context['recommended_links']})."
                : 'Internal links in this article now: unknown.',
            $candidates !== ''
                ? "INTERNAL LINK CANDIDATES (pages of this same site; link with [[Ln|anchor]]):\n{$candidates}"
                : 'INTERNAL LINK CANDIDATES: none. Do not add new links.',
            "Article title: {$page['title']}\nFocus keyword: ".($page['focus_keyword'] ?: '-'),
            'Current Google title: '.($page['meta_title'] ?: $page['title'])."\nCurrent Google description: ".($page['meta_description'] ?: '-'),
            $queryLines !== ''
                ? sprintf('Page in last 28 days: clicks %d (before: %s), impressions %d, average position %s',
                    $metrics['clicks'] ?? 0, $metrics['previous_clicks'] ?? '?', $metrics['impressions'] ?? 0, $metrics['position'] ?? '?')
                    ."\n\nSearches this page appears for (Search Console):\n{$queryLines}"
                : 'No Search Console data for this page yet.',
            ($context['images'] ?? []) !== []
                ? "IMAGES WITHOUT ALT (write image_alts):\n".collect($context['images'])
                    ->map(fn (array $i, int $n) => "[I{$n}] file: {$i['file']} | section: {$i['section']} | text near: {$i['near']}")->implode("\n")
                : 'IMAGES WITHOUT ALT: none (image_alts: []).',
            "ARTICLE (numbered paragraphs):\n".implode("\n", $documentLines),
        ]);
    }

    /** @param  array<int, int>  $blockIds */
    protected function editSchema(array $blockIds): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'meta_title' => ['type' => 'string'],
                'meta_description' => ['type' => 'string'],
                'intent' => ['type' => 'string', 'enum' => ['informational', 'commercial', 'transactional', 'navigational', 'local']],
                'entities' => ['type' => 'array', 'items' => ['type' => 'string']],
                'title' => ['type' => 'string'],
                'headings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']],
                        'required' => ['from', 'to'],
                        'additionalProperties' => false,
                    ],
                ],
                'edits' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_EDITS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'block' => ['type' => 'integer', 'enum' => array_values($blockIds)],
                            'action' => ['type' => 'string', 'enum' => [RefreshBlocks::REPLACE, RefreshBlocks::INSERT_AFTER]],
                            'content' => ['type' => 'string'],
                            'why' => ['type' => 'string'],
                        ],
                        'required' => ['block', 'action', 'content', 'why'],
                        'additionalProperties' => false,
                    ],
                ],
                'image_alts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['image' => ['type' => 'integer'], 'alt' => ['type' => 'string']],
                        'required' => ['image', 'alt'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['summary', 'meta_title', 'meta_description', 'intent', 'entities', 'title', 'headings', 'edits', 'image_alts'],
            'additionalProperties' => false,
        ];
    }

    /**
     * تغییری که کد (نه متن AI) روی HTML خام یک بخش می‌دهد، مثل alt تصویر یا H1 اضافه؛ هر کدام یک ردیف
     * در فهرست تغییرها تا صاحب سایت ببیند. بخشی که قبلاً تغییر کرده روی همان نسخه‌ی تازه عوض می‌شود.
     *
     * @param  array<int, array>  $sections  بخش‌های نتیجه بر اساس id
     * @param  array{id:int, heading:string, content:string}  $section  بخش در نسخه‌ی فعلی
     * @param  callable(string): string  $change
     * @param  array{why:string, before:?string, after:string}  $edit
     */
    protected function patchSection(array &$sections, array $section, callable $change, array $edit, int &$number): void
    {
        $entry = $sections[$section['id']] ?? ['id' => $section['id'], 'heading' => $section['heading'], 'content' => (string) $section['content'], 'instruction' => '', 'display' => null, 'edits' => []];
        $content = $change($entry['content']);

        if ($content === $entry['content']) {
            return;
        }

        $entry['content'] = $content;
        $entry['display'] = $entry['display'] !== null ? $change($entry['display']) : null;
        $entry['instruction'] = trim($entry['instruction'].' '.$edit['why']);
        $entry['edits'][] = ['n' => ++$number, 'action' => RefreshBlocks::REPLACE] + $edit;
        $sections[$section['id']] = $entry;
    }

    /**
     * اصلاح ارزان جمله‌های فارسیِ فقط متن‌های تازه (نه کل مقاله) با یک فراخوانی؛ اگر خروجی اصلاح
     * دوباره از بررسی ایمنی رد نشود جایگزین می‌شود، وگرنه همان متن قبلی می‌ماند.
     */
    protected function polishEdits(array $edits, string $format): array
    {
        if ($edits === [] || ! ContentLanguage::isPersian($this->language)) {
            return $edits;
        }

        $combined = implode("\n".self::POLISH_SEPARATOR."\n", array_column($edits, 'content'));
        $issues = [
            ...PersianText::findPhrases($combined, PersianText::AI_CLICHES),
            ...PersianWritingSkill::issues($combined),
            ...PersianText::latinWordIssues(strip_tags($combined)),
        ];

        if ($issues === []) {
            return $edits;
        }

        $polished = explode("\n".self::POLISH_SEPARATOR."\n", $this->polishLines(
            $combined,
            $issues,
            fn (string $line) => trim($line) !== self::POLISH_SEPARATOR && (
                PersianText::findPhrases($line, PersianText::AI_CLICHES) !== []
                || PersianWritingSkill::lineHasIssue($line)
                || PersianText::latinWords(strip_tags($line)) !== []
            ),
        ));

        if (count($polished) !== count($edits)) {
            return $edits;
        }

        foreach ($edits as $i => $edit) {
            $candidate = trim($polished[$i]);

            if ($candidate !== '' && RefreshLinks::markers($candidate) === RefreshLinks::markers($edit['content'])
                && RefreshBlocks::problems($edit['original'], $candidate, $format) === []) {
                $edits[$i]['content'] = $candidate;
            }
        }

        return $edits;
    }

    /** بعد از ساخت متن کامل بخش: بلوک‌های قفل‌شده و لینک‌ها همان‌هایی‌اند که بودند. */
    protected function sectionStillSafe(string $before, string $after, string $format): bool
    {
        if ($format === RefreshBlocks::HTML) {
            // فقط ایراد تازه مهم است؛ HTML قدیمی سایت ممکن است از قبل تگ جفت‌نشده داشته باشد
            return array_diff(PostHtml::problems($before, $after), PostHtml::problems($before, $before)) === [];
        }

        $old = RefreshBlocks::tokens($before, $format);
        $new = RefreshBlocks::tokens($after, $format);
        sort($old);
        sort($new);

        return $old === $new;
    }

    /**
     * عنوان مقاله و تیترهای اصلی در متن قفل‌اند؛ AI فقط سال تازه‌شان را پیشنهاد می‌دهد و اینجا روی متن
     * اصلی فقط عدد سال عوض می‌شود. هر تیتر تازه یک تغییر در فهرست تغییرهاست تا صاحب سایت ببیند.
     *
     * @param  array{sections: array, plan: array, links: array}  $result  خروجی proposeEdits
     * @param  array<int, array{id:int, heading:string, content:string}>  $before  بخش‌های نسخه‌ی فعلی، به ترتیب
     * @return array{0: array, 1: array<string, string>} [نتیجه با تیترهای تازه، ['title' => ...] اگر عنوان عوض شد]
     */
    protected function updateYears(array $result, array $before, string $format, string $title): array
    {
        $plan = (array) $result['plan'];
        $titlePairs = StaleYears::pairs($title, (string) ($plan['title'] ?? ''));
        $meta = $titlePairs ? ['title' => StaleYears::apply($title, $titlePairs)] : [];

        $proposed = [];
        foreach ((array) ($plan['headings'] ?? []) as $heading) {
            $proposed[StaleYears::key((string) ($heading['from'] ?? ''))] = (string) ($heading['to'] ?? '');
        }

        $sections = collect($result['sections'])->keyBy('id')->all();
        $number = (int) collect($result['sections'])->flatMap(fn (array $s) => array_column($s['edits'] ?? [], 'n'))->max();
        $why = ContentLanguage::isPersian($this->language) ? 'سال این تیتر به سال جاری به‌روز شد.' : 'The year in this heading was updated to the current year.';

        foreach ($before as $section) {
            $to = $proposed[StaleYears::key((string) $section['heading'])] ?? null;
            $pairs = $to !== null ? StaleYears::pairs((string) $section['heading'], $to) : null;

            if (! $pairs) {
                continue;
            }

            $heading = StaleYears::apply((string) $section['heading'], $pairs);
            $entry = $sections[$section['id']] ?? ['id' => $section['id'], 'heading' => $section['heading'], 'content' => (string) $section['content'], 'instruction' => '', 'display' => null, 'edits' => []];

            // در HTML تیتر جزو متن بخش است؛ در Markdown ستون جدای heading
            if ($format === RefreshBlocks::HTML) {
                $entry['content'] = PostHtml::retitle($entry['content'], $pairs);
                $entry['display'] = $entry['display'] !== null ? PostHtml::retitle($entry['display'], $pairs) : null;
            }

            $entry['heading'] = $heading;
            $entry['instruction'] = trim($entry['instruction'].' '.$why);
            $entry['edits'][] = ['n' => ++$number, 'action' => RefreshBlocks::REPLACE, 'why' => $why, 'before' => $section['heading'], 'after' => $heading];
            $sections[$section['id']] = $entry;
        }

        $order = array_flip(array_column($before, 'id'));
        uasort($sections, fn (array $a, array $b) => ($order[$a['id']] ?? 0) <=> ($order[$b['id']] ?? 0));
        $result['sections'] = array_values($sections);

        return [$result, $meta];
    }

    // ===============================================================
    //  انتشار و برگرداندن (داخل Job)
    // ===============================================================

    /** نسخه‌ی پیشنهادی را روی مقاله می‌نشاند و منتشر می‌کند؛ اگر انتشار شکست بخورد، مقاله به حالت قبل برمی‌گردد. */
    public function apply(ArticleRefresh $refresh): void
    {
        $this->switchVersion($refresh, from: 'before', to: 'after', successStatus: ArticleRefresh::STATUS_APPLIED, failStatus: ArticleRefresh::STATUS_READY);
    }

    public function revert(ArticleRefresh $refresh): void
    {
        $this->switchVersion($refresh, from: 'after', to: 'before', successStatus: ArticleRefresh::STATUS_REVERTED, failStatus: ArticleRefresh::STATUS_APPLIED);
    }

    protected function switchVersion(ArticleRefresh $refresh, string $from, string $to, string $successStatus, string $failStatus): void
    {
        $article = $refresh->article()->with('site')->firstOrFail();
        $sectionIds = array_column($refresh->after['sections'] ?? [], 'id');
        $metaKeys = array_keys($refresh->after['meta'] ?? []);

        // اگر کاربر بعد از ساخت پیشنهاد، مقاله را دستی ویرایش کرده، روی ویرایشش نوشته نمی‌شود
        if (! $this->matchesVersion($article, $this->version($refresh, $from), $sectionIds, $metaKeys)) {
            $refresh->update([
                'status' => $failStatus,
                'stage' => null,
                'error' => 'The article was edited after this suggestion was made. Nothing was changed so your edits aren\'t lost.',
            ]);

            return;
        }

        $this->writeVersion($article, $this->version($refresh, $to), $sectionIds, $metaKeys);
        $fresh = $article->fresh();
        $result = app(ArticlePublisherResolver::class)->for($fresh)->update($fresh);

        if ($result['ok'] ?? false) {
            $refresh->update([
                'status' => $successStatus,
                'stage' => null,
                'error' => null,
                'applied_at' => $successStatus === ArticleRefresh::STATUS_APPLIED ? now() : $refresh->applied_at,
            ]);

            return;
        }

        // سایت به‌روز نشد → مقاله‌ی داخلی هم به نسخه‌ی قبلی برمی‌گردد تا با سایت یکی بماند
        $this->writeVersion($article, $this->version($refresh, $from), $sectionIds, $metaKeys);
        $refresh->update([
            'status' => $failStatus,
            'stage' => null,
            'error' => 'Publishing to the site failed: '.Str::limit((string) ($result['message'] ?? 'Unknown error'), 500),
        ]);
    }

    /** @return array{meta: array<string, ?string>, sections: array<int, string>} محتوای هر بخش بر اساس id */
    protected function version(ArticleRefresh $refresh, string $which): array
    {
        $data = $which === 'after' ? $refresh->after : $refresh->before;

        return [
            'meta' => (array) ($data['meta'] ?? []),
            'sections' => collect($data['sections'] ?? [])->mapWithKeys(fn ($s) => [(int) $s['id'] => (string) $s['content']])->all(),
            'headings' => collect($data['sections'] ?? [])->filter(fn ($s) => isset($s['heading']))->mapWithKeys(fn ($s) => [(int) $s['id'] => (string) $s['heading']])->all(),
        ];
    }

    protected function matchesVersion(Article $article, array $version, array $sectionIds, array $metaKeys): bool
    {
        $current = ArticleSection::where('article_id', $article->id)->whereIn('id', $sectionIds)->get(['id', 'content', 'heading'])->keyBy('id');

        foreach ($sectionIds as $id) {
            if (! $current->has($id) || (string) $current[$id]->content !== ($version['sections'][$id] ?? null)) {
                return false;
            }

            if (isset($version['headings'][$id]) && (string) $current[$id]->heading !== $version['headings'][$id]) {
                return false;
            }
        }

        foreach ($metaKeys as $key) {
            if ((string) $article->{$key} !== (string) ($version['meta'][$key] ?? '')) {
                return false;
            }
        }

        return true;
    }

    protected function writeVersion(Article $article, array $version, array $sectionIds, array $metaKeys): void
    {
        DB::transaction(function () use ($article, $version, $sectionIds, $metaKeys) {
            foreach ($sectionIds as $id) {
                ArticleSection::where('article_id', $article->id)->whereKey($id)->update(
                    ['content' => $version['sections'][$id]] + (isset($version['headings'][$id]) ? ['heading' => $version['headings'][$id]] : []),
                );
            }

            if ($metaKeys !== []) {
                $article->update(array_intersect_key($version['meta'], array_flip($metaKeys)));
            }

            // پرسش تازه در بخش پرسش‌ها → اسکیمای FAQ هم با آن (و با برگرداندن، دوباره مثل قبل) ساخته می‌شود
            $sections = ArticleSection::where('article_id', $article->id)->orderBy('position')->get(['id', 'heading', 'content']);
            $faqTouched = $sections->whereIn('id', $sectionIds)->contains(fn ($s) => preg_match('/'.ContentAudit::FAQ_HEADING.'/u', (string) $s->heading));
            $faq = $faqTouched ? PostHtml::faqSchema(self::markdownHeadingsToHtml(
                $sections->map(fn ($s) => "## {$s->heading}\n\n{$s->content}")->implode("\n\n"),
            )) : null;

            if ($faq) {
                $article->update(['faq_schema' => $faq]);
            }
        });
    }

    /** تیترهای ##/### به h2/h3 و لینک و تأکید Markdown به متن ساده، فقط برای خواندن پرسش‌ها با PostHtml::faqSchema. */
    public static function markdownHeadingsToHtml(string $markdown): string
    {
        $text = (string) preg_replace(['/\[([^\]]*)\]\([^)]*\)/u', '/(\*\*|__)/u'], ['$1', ''], $markdown);

        return (string) preg_replace(['/^\s{0,3}###\s+(.+?)\s*$/mu', '/^\s{0,3}##\s+(.+?)\s*$/mu'], ['<h3>$1</h3>', '<h2>$1</h2>'], $text);
    }

    /** @return array{meta: array<string, ?string>, sections: array<int, array>} */
    protected function snapshot(Article $article): array
    {
        return [
            'meta' => [
                'title' => $article->title,
                'meta_title' => $article->meta_title,
                'meta_description' => $article->meta_description,
            ],
            'sections' => $article->sections()->get(['id', 'position', 'type', 'heading', 'content'])
                ->map(fn (ArticleSection $s) => $s->only(['id', 'position', 'type', 'heading', 'content']))
                ->all(),
        ];
    }

    // ===============================================================
    //  ابزارها
    // ===============================================================

    /**
     * تاریخ امروز، ایرادهای سئوی متن و صفحه‌های مرتبطِ همین سایت که می‌شود به آن‌ها لینک داد.
     *
     * @param  array<int, string>  $headings
     * @param  array<int, array{query?:string}>  $queries  جستجوهای سرچ کنسول این صفحه
     * @param  array<string, mixed>|null  $audit  اگر از قبل حساب شده (پست قدیمی)
     */
    protected function seoContext($site, ?string $selfUrl, string $title, ?string $focus, array $headings, string $content, string $format, ?CarbonInterface $updatedAt, array $queries, ?array $audit = null): array
    {
        $audit ??= ContentAudit::audit($content, $format, $site->domain);
        $topic = implode(' ', [$title, (string) $focus, ...$headings, ...array_slice(array_column($queries, 'query'), 0, 5)]);
        $competitors = $this->insights->competitorsForPage($site, PageUrl::hash($selfUrl));
        $uncovered = collect(self::uncoveredQueries($queries, (string) preg_replace('/<[^>]*>/', "\n", $content)))
            ->reject(fn (string $q) => isset($competitors[$q]))
            ->take(self::MAX_UNCOVERED_QUERIES)
            ->values()
            ->all();
        $tasks = ContentAudit::refreshTasks($audit, $format);

        if ($uncovered !== []) {
            $tasks[] = 'این جستجوهای سرچ کنسول (صفحه برایشان در گوگل دیده می‌شود) هنوز در متن مقاله نیامده‌اند: «'.implode('»، «', $uncovered).'». '
                .'هر کدام که به موضوع مقاله مربوط است (نه فقط اسم یک برند یا موضوع دیگر) باید جواب مستقیم بگیرد و کلمه‌هایش یک بار طبیعی در متن بیاید: '
                .'جستجوی پرنمایش‌تر یا با نیت جدا (قیمت، خرید، مقایسه، روش، شهر) با یک زیرتیتر به شکل همان جستجو یا سؤال + جواب؛ سؤال‌ها در پرسش‌های متداول؛ شکل دیگرِ همان حرف داخل پاراگراف مرتبط. '
                .'چند شکلِ یک جستجو را با هم در یک جا جواب بده و چیزی نساز (مثلاً عدد قیمت).';
        }

        return [
            'today' => ContentAudit::today(),
            'issues' => ContentAudit::issues($audit, $title, $updatedAt),
            'tasks' => $tasks,
            'uncovered_queries' => $uncovered,
            'owner_instructions' => AgentSetting::where('site_id', $site->id)->value('refresh_instructions'),
            'internal_links' => (int) $audit['internal_links'],
            'recommended_links' => ContentAudit::recommendedLinks((int) $audit['words']),
            'candidates' => app(InternalLinkCandidates::class)->forPage($site, $selfUrl, $topic, (array) ($audit['internal_urls'] ?? [])),
            // جستجوهای این صفحه که صفحه‌ی دیگری از سایت صفحه‌ی اصلی‌شان است
            'competitors' => $competitors,
        ];
    }

    /**
     * جستجوهایی (به ترتیب نمایش) که در متن جواب نگرفته‌اند: نه خود عبارت آمده، نه همه‌ی کلمه‌هایش در یک جمله.
     * «مالیاتهای» و «مالیات‌های»، و رقم فارسی و انگلیسی یکی حساب می‌شوند.
     *
     * @param  array<int, array{query?:string}>  $queries
     * @return array<int, string>
     */
    public static function uncoveredQueries(array $queries, string $text): array
    {
        $words = app(RelatedArticleLinkService::class);
        $sentences = collect(preg_split('/[.!?؟؛\n]+/u', $text))
            ->map(fn (string $s) => array_flip(explode(' ', $words->normalizePersianText($s))));
        $joined = str_replace(' ', '', $words->normalizePersianText($text));

        return collect($queries)->pluck('query')->filter()->unique()
            ->reject(function (string $query) use ($words, $sentences, $joined) {
                $q = $words->normalizePersianText($query);
                $needed = $words->meaningfulTokens($q);

                return $needed === []
                    || str_contains($joined, str_replace(' ', '', $q))
                    || $sentences->contains(fn (array $tokens) => collect($needed)->every(fn (string $t) => isset($tokens[$t])));
            })
            ->values()
            ->all();
    }

    /**
     * آدرس لینک‌ها قبل از AI با LINK_n عوض می‌شود تا نه AI و نه بازنویسی خط‌ها نتوانند آن را خراب کنند.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function maskLinks(string $content): array
    {
        $urls = [];

        $masked = (string) preg_replace_callback('/\]\(([^)\s]+)\)/u', function ($m) use (&$urls) {
            $placeholder = array_search($m[1], $urls, true) ?: 'LINK_'.(count($urls) + 1);
            $urls[$placeholder] = $m[1];

            return "]({$placeholder})";
        }, $content);

        return [$masked, $urls];
    }

    /**
     * فقط عنوان/توضیحی که طولش معقول است و واقعاً فرق کرده پیشنهاد می‌شود.
     *
     * @param  array{meta_title:?string, meta_description:?string}  $current
     */
    protected function cleanMeta(array $plan, array $current): array
    {
        $meta = [];
        $title = trim(str_replace(['«', '»'], '', (string) ($plan['meta_title'] ?? '')));
        $description = trim((string) ($plan['meta_description'] ?? ''));

        if (mb_strlen($title) >= 25 && mb_strlen($title) <= 70 && $title !== (string) ($current['meta_title'] ?? '')) {
            $meta['meta_title'] = ContentLanguage::isPersian($this->language) ? PersianText::normalize($title) : $title;
        }

        if (mb_strlen($description) >= 80 && mb_strlen($description) <= 180 && $description !== (string) ($current['meta_description'] ?? '')) {
            $meta['meta_description'] = ContentLanguage::isPersian($this->language) ? PersianText::normalize($description) : $description;
        }

        return $meta;
    }

    /** امضای سازگار با PolishesLines؛ مصرف با article_refresh_id ثبت می‌شود. */
    protected function chat(
        string $model,
        string $system,
        string $user,
        string $schemaName,
        array $schema,
        float $temperature = 0.7,
        int $timeout = 120,
        int $maxTokens = 4000,
    ): array {
        return $this->writer->chat(
            model: $model,
            system: $system,
            user: $user,
            schemaName: $schemaName,
            schema: $schema,
            temperature: $temperature,
            timeout: $timeout,
            maxTokens: $maxTokens,
            language: $this->language,
            usageMetadata: ['article_refresh_id' => $this->refreshId],
        );
    }

    protected function tokens(string $text): int
    {
        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN);
    }
}
