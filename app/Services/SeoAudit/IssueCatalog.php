<?php

namespace App\Services\SeoAudit;

/**
 * Every issue the SEO Doctor can find: category, severity, English text and how it is fixed.
 * fix: meta_title | meta_description | image_alt (AI) | h1_demote | arabic_chars | image_dimensions
 * (automatic, no AI) | null means a manual fix (guidance in how).
 * The front localizes title/description/how by issue code and falls back to this English text.
 */
final class IssueCatalog
{
    public const CATEGORIES = [
        'technical' => 'Technical SEO',
        'content' => 'Content and meta tags',
        'structure' => 'Page structure and links',
        'images' => 'Images',
        'schema' => 'Structured data',
    ];

    /** Score deducted per page for each issue. */
    public const WEIGHTS = ['error' => 10, 'warning' => 4, 'notice' => 1];

    /** Score deducted from the whole site for site-level issues. */
    public const SITE_WEIGHTS = ['error' => 8, 'warning' => 4, 'notice' => 1];

    public const AI_FIXES = ['meta_title', 'meta_description', 'image_alt', 'site_identity'];

    /** Fixes applied to site-wide settings (not to one page). */
    public const SITE_FIXES = ['site_visibility', 'site_identity', 'seo_essentials'];

    public const ISSUES = [
        // ─── The basics: why even the site's name does not show up on Google ───
        'site_search_hidden' => ['technical', 'error', 'The site is hidden from Google (noindex)', 'The "Discourage search engines from indexing this site" option is on, or the home page is noindex. Until this is fixed no page of the site, not even a search for the site\'s name, shows up on Google.', 'site_visibility', 'WordPress: Settings → Reading → untick "Discourage search engines from indexing this site". Shopify: Online Store → Preferences → remove the store password.'],
        'home_title_weak' => ['content', 'error', 'The home page title is weak or lacks the brand name', 'Google learns the site\'s name mostly from the home page title. A title like "Home" or one without the brand means even a search for your name may not reach you.', 'meta_title', null],
        'site_name_missing' => ['schema', 'warning', 'The site name is not declared for Google (WebSite schema)', 'Google reads the name it shows above results from the home page\'s WebSite structured data. Without it, only the domain may be shown.', 'site_identity', null],
        'site_tagline_default' => ['content', 'warning', 'Default WordPress tagline ("Just another WordPress site")', 'The default tagline appears in the home page title, description and Google results and makes the site look unprofessional.', 'site_identity', null],
        'no_seo_plugin' => ['technical', 'warning', 'No SEO plugin is installed', 'Without an SEO plugin, pages have no meta descriptions, social sharing tags or structured data. Sevof can take care of these itself.', 'seo_essentials', null],
        'plain_permalinks' => ['structure', 'warning', 'Page addresses are plain and meaningless (?p=123)', 'An address without words means nothing to Google or to people.', null, 'WordPress: Settings → Permalinks → choose "Post name" and save (old addresses redirect to the new ones automatically).'],
        'site_icon_missing' => ['content', 'notice', 'The site has no icon (favicon)', 'Google shows the site icon next to results; without one your result stands out less.', null, 'WordPress: Appearance → Customize → Site Identity → set "Site Icon" to a square image (at least 512×512). Shopify: Online Store → Themes → Customize → Theme settings → Favicon.'],

        // ─── SEO plugin settings (Yoast / Rank Math) ───
        'site_seo_plugins_conflict' => ['technical', 'error', 'Several SEO plugins are active at the same time', 'Each plugin outputs its own title, meta, schema and sitemap, so Google sees duplicate and conflicting tags.', null, 'Keep only one (Yoast or Rank Math). Before deactivating the others, move settings and metadata with that plugin\'s "Import" tool.'],
        'site_seo_plugin_noindex' => ['technical', 'error', 'The SEO plugin sets posts, pages, products or categories to noindex', 'A whole content type is set to "Show in search results: No" in the SEO plugin, so none of those pages appear on Google. This is usually left over from a previous SEO setup.', null, 'Yoast: SEO → Settings → Content types / Categories & tags → turn on "Show in search results". Rank Math: Titles & Meta → Post types / Taxonomies → untick "noindex" in Robots Meta.'],
        'site_seo_plugin_sitemap_off' => ['technical', 'warning', 'The SEO plugin\'s sitemap is turned off', 'Without a sitemap Google finds new pages and products later.', null, 'Yoast: SEO → Settings → Site features → turn on "XML sitemaps". Rank Math: Dashboard → Modules → enable "Sitemap". Then submit the sitemap URL in Search Console.'],
        'site_seo_plugin_org_missing' => ['schema', 'warning', 'The organization name or logo is empty in the SEO plugin', 'Google reads the brand name and logo for the knowledge panel and results from this section.', null, 'Yoast: SEO → Settings → Site representation → fill in the organization name and logo. Rank Math: Titles & Meta → Local SEO → fill in the name and logo.'],
        'site_seo_plugin_thin_archives' => ['structure', 'notice', 'Low-value archives (author, date, attachment) are indexed', 'These pages repeat the same posts and waste Google\'s crawl budget; attachment pages are just an image.', null, 'Yoast: SEO → Settings → disable author and date archives and turn off "Media pages". Rank Math: Titles & Meta → Authors / Misc → disable the archives and turn on attachment redirects under "Links".'],
        'site_seo_plugin_breadcrumbs_off' => ['structure', 'notice', 'Breadcrumbs are turned off', 'Breadcrumbs show Google the site structure and appear in results instead of the raw address.', null, 'Yoast: SEO → Settings → Breadcrumbs → turn on. Rank Math: General Settings → Breadcrumbs → enable (the theme must display them).'],

        // ─── Technical, site level ───
        'site_no_https' => ['technical', 'error', 'The site does not open over HTTPS', 'Browsers flag sites without HTTPS as not secure and Google ranks them lower.', null, 'Enable an SSL certificate (for example the free Let\'s Encrypt) in your hosting panel.'],
        'site_http_not_redirected' => ['technical', 'error', 'http is not redirected to https', 'Two versions of every page are reachable and link equity is split between them.', null, 'In your hosting panel or security plugin, turn on a 301 redirect from all http addresses to https.'],
        'site_www_duplicate' => ['technical', 'warning', 'The site opens both with and without www', 'Google may treat the two versions as separate sites (duplicate content).', null, 'Pick one as the main version and 301-redirect the other to it.'],
        'site_robots_missing' => ['technical', 'notice', 'There is no robots.txt file', 'Crawlers have no guidance and cannot find your sitemap address.', null, 'Create a robots.txt with a Sitemap line (Yoast or Rank Math do this for you).'],
        'site_robots_blocks_all' => ['technical', 'error', 'robots.txt blocks the whole site for Google', 'With "Disallow: /" no page of the site is crawled by Google.', null, 'Remove the "Disallow: /" line from robots.txt. WordPress: Settings → Reading → untick "Discourage search engines from indexing this site".'],
        'site_sitemap_missing' => ['technical', 'warning', 'No sitemap (sitemap.xml) was found', 'Google finds new and deep pages of the site later.', null, 'Enable the sitemap in Yoast or Rank Math and submit it in Search Console.'],
        'site_slow_server' => ['technical', 'error', 'The site\'s server responds very slowly', 'Pages take several seconds or do not respond at all. Google sees this too: it crawls fewer pages, indexes later and ranks slow pages lower.', null, 'Enable a caching plugin (LiteSpeed Cache or WP Rocket), remove heavy plugins, and use faster hosting or a CDN close to your visitors.'],
        'site_soft_404' => ['technical', 'error', 'A missing page returns status 200 (soft 404)', 'Wrong addresses show a normal page instead of a 404 error, so Google indexes worthless pages.', null, 'Configure the theme or server so that missing addresses return a real 404 status.'],
        'schema_org_missing' => ['schema', 'notice', 'The home page has no Organization or WebSite schema', 'Organization and WebSite help Google show the site\'s name, logo and search box correctly.', null, 'Complete the "Organization / Person" section and logo in Yoast or Rank Math.'],

        // ─── Technical, page level ───
        'page_4xx' => ['technical', 'error', 'Broken page (4xx error)', 'Links pointing to these pages lead people and Google to a dead end.', null, 'Fix internal links to this address, or 301-redirect it to a related page.'],
        'page_5xx' => ['technical', 'error', 'Server error (5xx)', 'The server returned an error for these pages; if it keeps happening Google drops them from results.', null, 'Check your host\'s error log (usually a plugin or a server resource limit).'],
        'page_unreachable' => ['technical', 'error', 'The page did not open (outage or timeout)', 'The server did not respond in time.', null, 'Check your hosting speed and stability.'],
        'redirect_chain' => ['technical', 'warning', 'Redirect chain', 'More than one redirect in a row slows the page down and weakens link equity.', null, 'Redirect the first address straight to the final destination.'],
        'redirect_loop' => ['technical', 'error', 'Redirect loop', 'The page redirects back to itself and never opens.', null, 'Check your redirect rules (the Redirection plugin, .htaccess or your platform\'s URL redirects).'],
        'internal_redirect_link' => ['technical', 'notice', 'Internal link to a redirecting address', 'Internal links should point straight to the final address.', null, 'Replace the links with the final address.'],
        'sitemap_bad_url' => ['technical', 'warning', 'Broken or redirecting address in the sitemap', 'A sitemap should only list healthy canonical addresses (status 200).', null, 'Regenerate the sitemap or remove these addresses from it.'],
        'noindex_in_sitemap' => ['technical', 'error', 'noindex page in the sitemap', 'You asked Google not to index the page but listed it in the sitemap.', null, 'If the page matters, remove noindex; otherwise remove it from the sitemap.'],
        'noindex' => ['technical', 'notice', 'The page is noindex', 'These pages are not shown on Google. If that is not intentional, it matters.', null, 'Turn off noindex in that page\'s SEO settings.'],
        'canonical_missing' => ['technical', 'notice', 'No canonical tag', 'Without a canonical, variants of an address (with parameters) look like duplicates.', 'seo_essentials', 'Yoast and Rank Math add the canonical tag automatically.'],
        'canonical_multiple' => ['technical', 'error', 'Several different canonical tags', 'When Google sees several canonicals it ignores all of them.', null, 'Usually two SEO plugins are active at once; deactivate one.'],
        'canonical_broken' => ['technical', 'error', 'The canonical points to a broken or redirecting page', 'The canonical must point to a healthy, final address.', null, 'Fix the canonical address in the page\'s SEO settings.'],
        'canonical_other' => ['technical', 'notice', 'The canonical points to another page', 'This page is not indexed itself and passes its value to another address. Check it if that is not intentional.', null, 'If the page stands on its own, set the canonical to its own address.'],
        'slow_page' => ['technical', 'warning', 'Slow page (over 1.5 seconds)', 'A slow server response hurts user experience and Core Web Vitals.', null, 'Look at a caching plugin (such as LiteSpeed Cache or WP Rocket) and faster hosting.'],
        'large_html' => ['technical', 'warning', 'Large HTML (over 1 MB)', 'A heavy page opens later and is crawled less.', null, 'Reduce page-builder bloat, inline scripts and repeated content.'],
        'mixed_content' => ['technical', 'warning', 'http resources on an https page (mixed content)', 'Browsers block these resources and the site loses its padlock.', null, 'Switch image and script addresses to https (for example with the Better Search Replace plugin).'],
        'viewport_missing' => ['technical', 'warning', 'No viewport meta tag', 'The page does not display properly on mobile, and Google evaluates sites on mobile.', null, 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to the theme\'s head.'],
        'lang_missing' => ['technical', 'notice', 'The page language (lang) is not set', 'Google and screen readers have to guess the page language.', null, 'WordPress: set the site language under Settings → General. Shopify: set the store\'s default language under Settings → Languages.'],
        'broken_external_link' => ['technical', 'warning', 'Broken external link', 'A link to a page that does not exist hurts user experience and Google\'s trust.', null, 'Fix or remove the link.'],
        'url_bad_format' => ['technical', 'notice', 'Poor URL structure', 'A very long address, capital letters, underscores or many parameters make it harder to read and share.', null, 'Use a short slug with hyphens and redirect the old address.'],

        // ─── Content ───
        'title_missing' => ['content', 'error', 'No SEO title', 'The title is the most important text Google shows in results.', 'meta_title', null],
        'title_short' => ['content', 'warning', 'The SEO title is too short', 'A title under 30 characters misses the chance to include the keyword and win clicks.', 'meta_title', null],
        'title_long' => ['content', 'warning', 'The SEO title is too long', 'Google truncates titles over 60 characters with "…".', 'meta_title', null],
        'title_duplicate' => ['content', 'warning', 'Duplicate SEO title', 'Several pages with the same title compete with each other for the same search.', 'meta_title', null],
        'title_multiple' => ['content', 'warning', 'Several title tags on the page', 'Usually both the theme and the SEO plugin output a title.', null, 'Disable one of the two sources (theme or plugin).'],
        'meta_desc_missing' => ['content', 'warning', 'No meta description', 'Google picks a snippet of text itself, which usually gets fewer clicks.', 'meta_description', null],
        'meta_desc_short' => ['content', 'notice', 'The meta description is short', 'A description under 70 characters has no room to convince the searcher.', 'meta_description', null],
        'meta_desc_long' => ['content', 'notice', 'The meta description is long', 'Google shows only about 160 characters.', 'meta_description', null],
        'meta_desc_duplicate' => ['content', 'warning', 'Duplicate meta description', 'Each page should have its own description.', 'meta_description', null],
        'thin_content' => ['content', 'warning', 'Thin content (under 300 words)', 'A page with little content usually does not fully answer the search and does not rank.', null, 'Expand the text from the "Update past articles" section.'],
        'duplicate_content' => ['content', 'warning', 'Duplicate content', 'The text of these pages is the same as another page on the site.', null, 'Make one canonical or write unique text for each.'],
        'arabic_chars' => ['content', 'warning', 'Arabic "ي" and "ك" instead of Persian "ی" and "ک"', 'Persian searches use "ی/ک"; Arabic letters stop the page from being found for the right word.', 'arabic_chars', null],
        'og_missing' => ['content', 'notice', 'Social sharing tags (Open Graph) are incomplete', 'Links to the page on WhatsApp, Facebook, X and other networks appear without a proper title or image.', 'seo_essentials', 'Enable the "Social" section in the SEO plugin and set a default image.'],

        // ─── Structure ───
        'h1_missing' => ['structure', 'error', 'No H1 tag', 'The H1 tells Google the main topic of the page.', null, 'The theme should display the page title as an H1; otherwise add an H1 heading at the top of the content.'],
        'h1_multiple' => ['structure', 'warning', 'Several H1 tags', 'Several H1s make the main topic of the page unclear.', 'h1_demote', 'Turn the extra H1s into H2s.'],
        'heading_skip' => ['structure', 'notice', 'Skipped heading levels', 'For example an H4 comes straight after an H2, which breaks the logical structure of the text.', null, 'Use heading levels in order (H2, H3, …).'],
        'heading_empty' => ['structure', 'notice', 'Empty heading', 'A heading tag without text means nothing to Google or screen readers.', null, 'Remove the empty heading or give it text.'],
        'deep_page' => ['structure', 'warning', 'Deep page (more than 3 clicks from the home page)', 'Google crawls deep pages less and values them less.', null, 'Link to these pages from the home page, menu or categories.'],
        'orphan_page' => ['structure', 'warning', 'Orphan page (no incoming internal links)', 'It is only in the sitemap and no page links to it.', null, 'Link to it from related articles or categories.'],
        'few_inlinks' => ['structure', 'notice', 'Weak internal linking (only one incoming link)', 'A page with a single internal link gets little authority from the rest of the site.', null, 'Link to it from several other related pages.'],
        'no_internal_outlinks' => ['structure', 'notice', 'No internal links to other pages', 'The page is a dead end and does not lead people or Google to the rest of the site.', null, 'Link to related pages in the text.'],

        // ─── Images ───
        'img_alt_missing' => ['images', 'warning', 'Image without alt text', 'Google understands an image through its alt; without it the image is not found in image search.', 'image_alt', null],
        'img_no_dimensions' => ['images', 'notice', 'Image without dimensions (width/height) in HTML', 'The layout shifts while the page loads (poor CLS).', 'image_dimensions', null],
        'site_template_img_alt' => ['images', 'warning', 'Theme images without alt text', 'These images (such as the logo, trust badges and footer icons) repeat on almost every page and come from the site\'s theme, not from page content.', null, 'Set alt text for these images in the theme or footer settings; fix it once and every page is fixed. Purely decorative images may have no alt.'],
        'site_template_img_size' => ['images', 'notice', 'Theme images without dimensions (width/height)', 'These images repeat on almost every page and come from the site\'s theme, not from page content.', null, 'Set width and height for these images in the theme; fix it once and every page is fixed.'],
        'site_template_broken_link' => ['technical', 'warning', 'Broken link in the site theme (on every page)', 'These links (usually social networks or badges in the footer or menu) repeat on almost every page and return an error (404).', null, 'Enter the correct address for each link in the theme\'s footer or social settings, or remove it; fix it once and every page is fixed.'],
        'site_name_title_long' => ['content', 'warning', 'The store name is too long for the end of page titles', 'The store platform appends the store name to every page title; at this length no title stays under 60 characters and Google truncates them all with "…".', null, 'Shorten the store name in the store\'s general settings (for example just the brand, 20 characters at most) and put the description and slogan in the home page meta description.'],
        'img_heavy' => ['images', 'warning', 'Heavy image (over 200 KB)', 'Heavy images are the biggest cause of slow pages.', null, 'Compress the image, or use a plugin such as Converter for Media.'],
        'img_old_format' => ['images', 'notice', 'Old image format (JPG/PNG/GIF)', 'WebP or AVIF are up to 30% lighter at the same quality.', null, 'Convert images to WebP.'],
        'img_oversized' => ['images', 'notice', 'Image dimensions far larger than the displayed size', 'The image downloaded is more than twice the size it is displayed at.', null, 'Choose a suitable image size in the editor or upload a smaller image.'],
        'img_broken' => ['images', 'error', 'Broken image', 'The image address returns an error and an empty box is shown instead.', null, 'Upload the image again or remove it from the page.'],

        // ─── Structured data ───
        'schema_invalid' => ['schema', 'error', 'Invalid schema (broken JSON-LD)', 'Google ignores broken JSON-LD entirely.', null, 'Check and fix the schema code with the Schema Markup Validator.'],
        'schema_product_incomplete' => ['schema', 'warning', 'Incomplete Product schema', 'Without price, availability or name, stars and price are not shown in Google results.', null, 'Fill in price and stock for the product and keep the SEO plugin up to date.'],
        'schema_product_missing' => ['schema', 'warning', 'The product page has no Product schema', 'A product without schema does not show price and availability in Google results.', null, 'WooCommerce with Yoast/Rank Math (and Shopify themes) generate this schema automatically; check that it has not been disabled.'],
        'schema_article_incomplete' => ['schema', 'warning', 'Incomplete Article schema', 'The article\'s headline, publish date, author or image is missing from the schema.', null, 'Set the content type to "Article" in the SEO plugin and fill in the featured image and author.'],
        'schema_breadcrumb_incomplete' => ['schema', 'warning', 'Incomplete Breadcrumb schema', 'Each breadcrumb step needs a name, position and address.', null, 'Check the SEO plugin\'s breadcrumb settings.'],
        'schema_duplicate' => ['schema', 'warning', 'Duplicate schema', 'The same schema type appears several times on the page (usually two plugins at once).', null, 'Turn off schema output in one of the plugins.'],
    ];

    public static function get(string $code): array
    {
        [$category, $severity, $title, $description, $fix, $how] = self::ISSUES[$code];

        return compact('code', 'category', 'severity', 'title', 'description', 'fix', 'how');
    }

    public static function severity(string $code): string
    {
        return self::ISSUES[$code][1];
    }

    public static function category(string $code): string
    {
        return self::ISSUES[$code][0];
    }

    public static function fixType(string $code): ?string
    {
        return self::ISSUES[$code][4];
    }
}
