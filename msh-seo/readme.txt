=== MSH SEO ===
Contributors: technobelievesolutions
Tags: seo, schema, xml sitemap, redirects, meta description
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

On-page SEO, schema, sitemaps and redirects that work without an account, with optional AI features from Marketing So High.

== Description ==

MSH SEO is an on-page SEO toolkit for WordPress. Everything in the first list below runs inside your site and needs no account. The features in the second list use the Marketing So High service and only work after you connect the plugin with an API key.

= Works without an account =

**SEO analysis in the editor**
* SEO score from 14 on-page checks, calculated in your browser and on your server
* Focus keyword, keyword density, readability and heading checks
* Internal and external link counts, image alt text checks

**Meta tags and social previews**
* Meta title and description editor with a live search result preview
* Open Graph and Twitter Card tags
* Facebook, LinkedIn and X preview panel

**Schema markup**
* JSON-LD structured data (Article, FAQ, HowTo and more), with a per-post schema type selector
* WooCommerce Product schema with GTIN, MPN and brand fields, including variable products

**Technical SEO**
* XML sitemaps
* 301 and 302 redirect manager with a 404 log
* Noindex controls for date archives, tags and author pages
* Breadcrumbs with JSON-LD (shortcode: [msh_seo_breadcrumbs])
* Image SEO: descriptive file names and alt text on upload
* llms.txt and llms-full.txt, and robots.txt rules for AI crawlers
* Checks under Tools > Site Health for the redirect engine and plugin conflicts

**Content tools**
* Weekly content freshness scan with a badge in the Posts list
* Answer engine (AEO) score: 11 checks for how citable a post is
* Import titles and descriptions from Yoast SEO, Rank Math and All in One SEO, without touching their data
* SEO overview page and dashboard widget

**Instant indexing (sends data to IndexNow)**
* When a post is published or updated, its URL is submitted to IndexNow so Bing, Yandex, Seznam, Naver and other participating search engines can find it quickly. This is on by default and can be switched off under MSH SEO > Settings. See External services below.

**Google Analytics tag (optional)**
* Enter your GA4 measurement id under MSH SEO > Settings and the plugin adds Google's standard tag to your pages. Nothing loads until you do. See External services below.

= Needs a Marketing So High account =

These features send data to Marketing So High and only work once you enter an API key under MSH SEO > Settings. A free plan includes 50 AI operations a month.

* AI analysis of the post you are editing, with suggested fixes
* AI-generated meta titles and descriptions
* Keyword data for your focus keyword
* Internal link suggestions drawn from your own published posts
* Automatic repair of broken links: 404s are matched to the right page and redirects are created for you
* Smart call-to-action blocks, with conversion tracking
* Sending a post to the social channels connected in your MSH account
* Publishing articles written in the MSH dashboard straight to WordPress, and refreshing older posts from it (Autopilot)

= Free tools, no plugin needed =

* [AI Visibility Check](https://marketingsohigh.com/tools/ai-visibility?utm_source=wordpress.org&utm_medium=readme&utm_campaign=msh-seo): see whether Google's AI quotes your site for the searches that matter to you, and which sites it quotes instead.
* [llms.txt generator](https://marketingsohigh.com/tools/llms-txt?utm_source=wordpress.org&utm_medium=readme&utm_campaign=msh-seo): build an llms.txt for any website from its sitemap. This plugin serves one for you automatically.

= Source code and build tools =

The editor sidebar is written in React and compiled with @wordpress/scripts. The human-readable source is included in the plugin's `src` folder and published at https://github.com/sroay/msh-seo-plugin. To rebuild `build/index.js`, run `npm install` and then `npm run build` in the plugin folder.

== Installation ==

1. Upload the `msh-seo` folder to the `/wp-content/plugins/` directory, or install the plugin from the Plugins screen.
2. Activate the plugin through the Plugins menu in WordPress.
3. Open any post in the block editor to see the MSH SEO sidebar.
4. Optional: go to MSH SEO > Settings and enter a Marketing So High API key to turn on the AI features.

== Frequently Asked Questions ==

= Do I need a Marketing So High account? =

No. Everything listed under "Works without an account" runs without one. An account is only needed for the features listed under "Needs a Marketing So High account".

= Does the plugin send any data without an account? =

Only in two cases, both described in External services below. IndexNow submissions send the URL of a post when it is published or updated; this is on by default and can be switched off under MSH SEO > Settings. The Google Analytics tag loads only if you enter a measurement id. Nothing is sent to Marketing So High until you enter an API key.

= Is there a free plan? =

Yes. The free Marketing So High plan includes 50 AI operations a month. When they are used up the AI features pause until the next month; nothing else stops working.

= Does this conflict with other SEO plugins? =

If Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework or Slim SEO is active, MSH SEO detects it and stops printing meta tags, schema and sitemaps, so pages never get duplicates. A notice tells you when this happens. Redirects, the 404 log, Site Health checks, the AI features and the Google and Bing site-verification tags keep working.

To switch over completely, use MSH SEO > Import SEO to copy your titles and descriptions from Yoast SEO or Rank Math, then deactivate the old plugin.

= How do I check whether the plugin is working? =

Go to Tools > Site Health. MSH SEO adds checks for its connection, its redirect engine and plugin conflicts. The Info tab has an MSH SEO section to paste into a support request.

= The plugin's scheduled tasks do not seem to run =

WordPress runs scheduled tasks when someone visits the site, so a site with very little traffic can go a long time without them. Your host may offer a real system cron, which is more reliable.

= How do I remove it completely? =

Deactivate and delete the plugin. To also remove its data, drop the database tables ending in msh_seo_redirects and msh_seo_404_log, and delete the options whose names begin with msh_seo_.

= What is IndexNow? =

IndexNow is an open protocol that lets a site tell search engines a page has been added or changed, instead of waiting for them to crawl it. It is supported by Bing, Yandex, Seznam, Naver and others.

= Does it work with WooCommerce? =

Yes. When WooCommerce is active, MSH SEO adds Product schema, GTIN, MPN and brand fields, and product-specific SEO checks.

= What is AEO? =

Answer Engine Optimization is about making content easy for AI search tools such as Google AI Overviews, ChatGPT and Perplexity to cite. MSH SEO scores posts on 11 checks for this.

== Screenshots ==

1. The MSH SEO panel in the block editor: focus keyword and an SEO score from 14 on-page checks
2. Meta title and description with a live search result preview and character counts
3. Social preview for Facebook, LinkedIn and X, and the per-post schema type selector
4. The SEO overview: site score, issues sorted by impact, and one-click fixes
5. The redirect manager with the 404 log underneath
6. Settings: feature status, indexing, and the optional Marketing So High connection

== External services ==

MSH SEO connects to the services below. Each entry says what is sent, when, and whether you can turn it off. The plugin also makes requests to your own site, for example to confirm the IndexNow key file is reachable; those stay between your server and your site.

**1. IndexNow (api.indexnow.org)**

Used to tell search engines about new and updated posts. When a post is published or updated, the plugin sends your site's hostname, the post's URL, your sitemap URL, and a key the plugin generates for your site. The key is also served at yoursite.com/KEY.txt so the search engines can confirm the submission came from your site. IndexNow shares each submission with the participating search engines, including Bing, Yandex, Seznam and Naver. No account is needed. This is on by default and can be switched off under MSH SEO > Settings > IndexNow.

Terms of Service: https://www.indexnow.org/terms
Microsoft Privacy Statement: https://privacy.microsoft.com/privacystatement
Yandex Privacy Policy: https://yandex.com/legal/confidential/
Seznam Privacy Policy: https://o-seznam.cz/pravni-informace/ochrana-udaju/
Naver Privacy Policy: https://www.naver.com/policy/privacy

**2. Google Analytics (www.googletagmanager.com)**

Off until you enter a GA4 measurement id under MSH SEO > Settings > Google Analytics (a connected Marketing So High dashboard can fill it in for you). Once an id is set, every front-end page loads Google's gtag.js and your visitors' page views are reported to your own Google Analytics property. Because this sends visitor data to Google under your account, your privacy policy should mention it and any consent tool you use should cover it. Clear the field to stop the tag loading.

Terms of Service: https://marketingplatform.google.com/about/analytics/terms/us/
Privacy Policy: https://policies.google.com/privacy

**3. Google Indexing API (oauth2.googleapis.com, indexing.googleapis.com)**

Off unless you paste your own Google Cloud service-account key under MSH SEO > Settings > Google Indexing API. When a post is published or updated, the plugin sends the post's URL to Google, authenticated with your key.

Terms of Service: https://policies.google.com/terms
Privacy Policy: https://policies.google.com/privacy

**4. Marketing So High (app.marketingsohigh.com)**

Provides the features listed under "Needs a Marketing So High account". Nothing is sent until you enter an API key under MSH SEO > Settings. After that:

* Daily health report: your site URL; the plugin, WordPress and PHP versions; whether each feature is working; the number of redirect rules; the URLs in your 404 log with their hit counts, referrers and user agents; and the URLs and titles of your published posts and pages, so broken links can be matched to the right page.
* Weekly content reports: for each published post, its title, URL, slug, publish and modified dates, word count, and counts of headings, links and images; plus a summary of how many posts are fresh or stale, with the stale ones listed.
* When you use an AI feature in the editor: the post's title, content, focus keyword and URL; for internal link suggestions, also the titles and URLs of your recent published posts and pages.
* Smart call-to-action blocks: the plugin fetches their wording from Marketing So High, and forwards which block a visitor saw or clicked and on which page. No visitor identity is sent.
* Sending a post to your social channels: the post's title, excerpt, text, URL, featured image URL and the channels you picked.
* Newsletter form: shown under posts only if your Marketing So High account has a newsletter. A visitor who fills it in sends their email address and the site's hostname from their own browser to the newsletter's double opt-in endpoint, and is not subscribed until they confirm by email.
* Main pages: when you ask the dashboard to look at your pages, it reads the names, addresses and page types of your published pages and the search titles and descriptions saved for them, those in Yoast SEO or Rank Math included. After you approve new words there, it saves them in those two fields.
* When the dashboard publishes an article to your site, the plugin downloads the article's featured image from the address the dashboard supplies.

No user accounts, passwords or comment content are sent.

Terms of Service: https://marketingsohigh.com/terms
Privacy Policy: https://marketingsohigh.com/privacy

== Changelog ==

= 1.8.0 =
* New: topic hubs. Marketing So High can add one page that lists your articles by topic, a line above each article that leads back to it, and a short list of related articles below. The text of your articles is not changed: switch the plugin off and they are as you wrote them.
* New: two articles about the same thing can be merged after you approve it. The old address leads to the article that stays in one step, and the old article stays in WordPress.
* Everything a hub changes can be taken back from your Marketing So High account.

= 1.6.7 =
* Undo for main pages: the old search title and description go back exactly as they were, however long, and with the variables Yoast SEO and Rank Math use. It also works on a page that was taken offline since, and on a site that has another SEO plugin by now.
* Fixed: a good description could be taken for garbled text when it had a name like "SaaS" or "WordPress" and a long word like "automatically" in it. It was then not shown, and "Auto-Generate All" would have replaced it. What you write yourself is now always shown.
* Fixed: themes that write their own title, like Divi, hid the search title saved for a page or post.
* Fixed: search titles imported from Yoast SEO, Rank Math or All in One SEO could show codes like "%%sep%% %%sitename%%". The page's name, the site's name and the like are now filled in.
* Fixed: the search title and description saved for your WooCommerce shop page were not used.
* Fixed: a home page with your latest posts could take the description and the address of a page that used to be the blog.
* Fixed: in the Schema panel, "FAQ Page" and "How-To" now add that markup, and "None" switches the page's markup off. A page set to Article was marked up as a WebPage in 1.6.6.

= 1.6.6 =
* MSH can suggest a better search title and description for your main pages (home, services, contact), and set them after you approve. Only those two fields can be changed: the page's text, design and address are never written. With Yoast SEO or Rank Math active, their fields are used.
* Fixed: pages were marked up as an Article with an author. Pages now carry WebPage, AboutPage or ContactPage.
* Fixed: the title saved for your blog page (Settings > Reading > Posts page) was not used.

= 1.6.5 =
* Fixed: with Yoast SEO, Rank Math or another SEO plugin active, MSH SEO still printed its own schema, so posts carried two article graphs. Schema now stands down with the titles, descriptions and sitemaps, as described above.
* Fixed: WooCommerce product pages carried the product's schema three times (twice from MSH SEO, once from WooCommerce). They now carry one Product block, MSH SEO's, which has the same offers, ratings and reviews plus brand, GTIN and MPN. With another SEO plugin active, WooCommerce's own block stays and MSH SEO adds GTIN and MPN to it.
* Fixed: on a site set to discourage search engines (Settings > Reading), MSH SEO printed an "index, follow" robots tag next to WordPress's "noindex, nofollow". It now leaves the robots tag to WordPress there.

= 1.6.4 =
* MSH can add, change and list redirects at once through a signed route (msh-seo/v2/redirects). Rules are checked (same-site address, no loops) and chains are kept to one hop: if A goes to B and B goes to C, A goes to C. 410 Gone rules are supported. The daily check-in never removes these rules.
* MSH can take a page down through a signed route: back to draft, to the trash, or to the trash with a 301 to another page and an IndexNow notice for the old address.
* The plugin now tells MSH, signed and within seconds, when a person edits an MSH article (title, description, text or address), trashes or deletes one, or adds a redirect in the WordPress admin, so MSH stops rewriting what a person just changed. Events carry ids and addresses only, never comments or e-mail addresses, and are retried by the daily check-in if MSH could not be reached.
* A redirect MSH writes for /page/ now also answers /page, and the other way round. Rules you write by hand keep matching exactly.

= 1.6.3 =
* New "Locations" post type (msh_location) for city and area pages MSH writes through the signed content route. Address slug is /locations/ by default; change it with the msh_seo_location_slug option or filter.
* "Where we work" hub: the archive lists every published location by title, with its own title, description and canonical.
* Location pages print the JSON-LD MSH sent once (Service, areaServed, breadcrumbs, FAQ) instead of also adding the default article and breadcrumb markup.
* New sitemap-locations.xml with accurate lastmod, listed in the sitemap index once a location is published. Locations are announced to IndexNow like posts, and the breadcrumb trail reads Home > Where we work > City.

= 1.6.2 =
* MSH can write pages and any public post type through one signed route (msh-seo/v2/content): parent, template, categories and tags (created when missing), featured image, and an SEO block with title, description, canonical, robots (index/follow), OG image and extra JSON-LD.
* Per-page canonical, nofollow and OG image are printed in the head; extra JSON-LD joins the page's schema graph.

= 1.6.1 =
* Signed MSH routes are never cached: no-store headers on every msh-seo/v2 answer, and page-cache plugins (LiteSpeed and others honouring DONOTCACHEPAGE) are told not to keep them.

= 1.6.0 =
* Signed connection: the site shares a random signing secret with MSH once, and MSH signs every request to the new msh-seo/v2 routes (timestamp, single-use nonce, HMAC-SHA256). Rotate it from Settings.
* New signed health route for MSH (version, conflicts, IndexNow, cron, page cache).
* The stored API key and the signing secret are encrypted with a fresh random IV on every write (AES-256-GCM); keys saved by older versions are re-saved on first read.

= 1.5.12 =
* New: on a site connected to MSH, a small tracking script from MSH loads on every front-end page (not for logged-in users, and not for visitors who send Do Not Track or Global Privacy Control). It remembers the first source of each visitor in a first-party cookie, counts page views where nothing else does, and counts views and clicks on this plugin's call-to-action boxes, so the MSH funnel report can show which articles bring signups. Nothing personal is stored. Switch it off in MSH SEO > Settings > Visitor attribution, or with the `msh_seo_attr_enabled` option.
* New: option `msh_seo_attr_signup_hosts`: hosts of your own signup page; links to them carry the visitor's first source.
* The site is named by a key MSH sends in the daily check-in; until it arrives the script still sets the cookie but no events are counted.

= 1.5.11 =
* New: when a person edits a post's SEO title or description in WordPress, the plugin notes it and the daily check-in tells MSH, which then leaves that title and description alone for 30 days instead of rewriting them.

= 1.5.10 =
* New: each post gets a short call-to-action box after the first paragraph (or the quick-answer box) and before the middle H2, worded for the post's topic and the site's offer. Links carry UTM tags. Override per post with the `msh_cta_override` meta; turn off with the `msh_seo_pcta_enabled` option.

= 1.5.9 =
* Fixed: posts whose body already carries a FAQPage block (MSH writes one into every article) no longer get a second FAQPage from the plugin. Google reported the pair as duplicate structured data.
* New: IndexNow now also hears about addresses that stop being pages. Unpublishing, trashing or making a post private, and every new redirect (added by hand or by MSH), sends the old address to Bing, Yandex, Seznam and Naver so they follow the change now instead of on a later crawl.
* New: robots.txt names the answer-engine fetchers too (OAI-SearchBot, ChatGPT-User, Claude-SearchBot, Claude-User, Perplexity-User, Applebot-Extended), each allowed unless you block it in the settings.

= 1.5.8 =
* Fixed: when Yoast SEO, Rank Math or another SEO plugin was active, MSH SEO also stopped printing the Google and Bing site-verification tags, so the one-click Search Console connect could never finish on those sites. The verification tags now print on every site; titles, descriptions, schema and sitemaps still stand down as before.
* Fixed: MSH SEO titles could still be applied to the page title while another SEO plugin was in charge of the head. The title now stands down with the other meta tags.

= 1.5.7 =
* Fixed: on a site that shows its latest posts on the front page, the blog listing (and every /page/N/) named its first post as its canonical address, so search engines treated the listing as a copy of one article. Each listing page now points to itself.
* Changed: IndexNow announces a new post immediately, and an edit to an already-published post at most once a week, instead of on every save. The sitemap address is no longer sent with each submission; register sitemaps with search engines directly.

= 1.5.6 =
* Changed: the plugin's admin screens now carry the current Marketing So High identity. Appearance only — no change to what the plugin does, what it stores, or anything it outputs on your site.

= 1.5.5 =
* Changed: links from the plugin to the Marketing So High dashboard carry UTM tags (utm_source=wp-plugin), so visits that came from the plugin can be counted. Only the link you click is tagged; the plugin sends no data.
* Improved: links that open in a new tab use rel="noopener".
* Readme: links to two free tools, the AI Visibility Check and the llms.txt generator.

= 1.5.4 =
* Security: automatic image renaming on upload now uses the post only when the upload carries WordPress's upload nonce and you can edit that post.
* Security: the bulk re-indexing notice checks a nonce before showing its count.
* Improved: the settings page script and the answer-box and call-to-action styles now load from files instead of inline code, and connection messages are shown as plain text.

= 1.5.3 =
* Fixed: on a site installed in a subfolder (example.com/blog), /blog/sitemap.xml returned a 404. Sitemap addresses are now matched relative to where WordPress is installed.
* Fixed: the sitemap is also served at /wp-sitemap.xml, WordPress's own sitemap address, so links and search console submissions made before installing the plugin keep working.
* Fixed: WordPress's core sitemap was switched off even when another SEO plugin was active and MSH SEO was not serving a sitemap.

= 1.5.2 =
* Added: the daily health report now says whether search engines can read the site's IndexNow key file. On sites whose front end does not serve WordPress's files, submissions were being ignored without any warning.

= 1.5.1 =
* Fixed: a redirect MSH created automatically for a broken link could hide a post published later at the same address, sending every visitor elsewhere. Automatic redirects now apply only while the address is still a 404, and new ones are not created for addresses that already have a published post or page. Redirects you add yourself are unchanged.

= 1.5.0 =
* Changed: every option, post meta key, database table, transient, AJAX action, nonce and class now uses the msh_seo prefix, as WordPress.org requires. Existing data is moved to the new names automatically on the first page load after the update, including redirect rules, the 404 log and focus keywords.
* Changed: all CSS and JavaScript is loaded with wp_enqueue_style and wp_enqueue_script from files in the assets folder. Nothing is printed inline any more.
* Security: JSON-LD is encoded with JSON_HEX_TAG, so text containing a closing script tag cannot break out of the schema block.
* Security: SEO meta fields and the local analysis and link suggestion endpoints now check that the user may edit the specific post, not just posts in general.
* Fixed: sitemap requests no longer switch page caching off for every URL on the site.
* Removed: the Google and Bing sitemap pings. Both endpoints were retired by the search engines and did nothing; IndexNow covers the same need.
* New: settings to switch IndexNow off and to enter or remove a Google Analytics measurement id.
* New: the source for the editor sidebar ships in the src folder, with build instructions in this readme.

= 1.4.1 =
* Fixed: on a headless site, IndexNow was told about WordPress's permalink (example.com/my-post/) instead of the address the front end serves (example.com/blog/my-post), so search engines were handed a redirect. Before submitting, the plugin now follows redirects on the live site and sends the address that answers. A bulk re-submit learns the pattern from one post of each type rather than checking every URL. Anything uncertain keeps the permalink.
* Fixed: IndexNow answers 200 before it verifies the key, then drops the URLs if the key file cannot be fetched. The submission log recorded those as successes. The plugin now checks that the key file is reachable at the key location and marks the submission failed, with the reason, when it is not.

= 1.4.0 =
* New: an author box under every post with the founder's name, role, a one-line bio and profile links, delivered by the MSH dashboard. Readers and answer engines see who is speaking. Turn off with the msh_seo_author_box_enabled option.
* New: a newsletter signup form under every post that posts to the MSH newsletter's double-opt-in endpoint. Only appears on sites whose organisation owns a newsletter. Turn off with the msh_seo_newsletter_enabled option.
* New: Bing Webmaster Tools verification tag, delivered from the dashboard like the Google one.

For releases before 1.3.0, see [changelog.txt](https://plugins.svn.wordpress.org/msh-seo/trunk/changelog.txt).

== Upgrade Notice ==

= 1.8.0 =
Topic hubs: a page that lists your articles by topic, with links between them, without changing the articles.

= 1.6.7 =
The search titles and descriptions you save are shown, also on Divi and on the shop page, and what MSH changed can be put back exactly.

= 1.6.6 =
Main pages get the right page type for search engines, and MSH can set their search title and description after you approve.

= 1.6.5 =
Recommended if you also run Yoast SEO or another SEO plugin: posts carried a second, duplicate schema graph from MSH SEO. Also fixes triple Product schema on WooCommerce product pages. Fixed.

= 1.5.8 =
Recommended if you also run Yoast SEO or Rank Math: Search Console could not be connected from MSH, because the verification tag was left out. Fixed.

= 1.5.7 =
Recommended if your latest posts are your front page: the blog listing told search engines it was a copy of its first post. Fixed.

= 1.5.0 =
Renames the plugin's stored data to the msh_seo prefix. The move happens automatically on the first page load after updating; no action is needed.

= 0.6.0 =
New Gutenberg sidebar panels: Social Preview, Schema Selector. Enhanced dashboard widget. Bug fixes.
