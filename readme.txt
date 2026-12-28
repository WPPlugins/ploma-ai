=== Ploma AI ===
Contributors: ploma
Tags: ai writer, blog, seo, content, auto post
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ploma plans the topics your site should rank for, writes the articles with pictures, and publishes them here as posts. Your first 2 articles are free.

== Description ==

Ploma is a content team for founders and small businesses that need a blog but don't have time to write one.

It reads your website (and your Google Search Console, if you connect it), finds the topics your customers search for, writes each article with pictures, FAQs and links to your other pages, and checks it before it goes out. This plugin brings those articles into WordPress on the days you choose.

**What the plugin does**

* Creates each Ploma article as a WordPress post: title, slug, excerpt, body and category.
* Downloads the featured image and the pictures in the article into your Media Library, so they are served from your own site.
* Fills the SEO title and meta description in Yoast SEO, Rank Math or All in One SEO, whichever you use.
* Adds a key takeaways box and an FAQ section, with FAQ structured data for Google and AI answer engines on every post that has questions, whether they sit in the article or in their own field. You can turn either off and keep them as post fields (also ACF fields named takeaways or faqs) for your theme to show its own way.
* Publishes on the date set in Ploma, or saves the post as a draft for you to review first.
* Your site fetches the articles itself every minute, so there is no firewall rule or open port to set up.

**What you need**

A Ploma account. You can create one free and get your first 2 articles written for your site, with no card. More articles each month need a paid plan: see [plans and prices](https://www.ploma.in/pricing).

== Installation ==

1. Install and activate the plugin from Plugins → Add New (search for "Ploma AI").
2. Open Settings → Ploma AI and click Connect to Ploma.
3. Sign in to Ploma, or create a free account and add your website. Pick the project and click Connect. You come back to WordPress with the key saved.
4. Plan your first articles in Ploma. Each one appears here as a post on its day.

You can also paste a key instead: in Ploma, open Settings → Publish to → WordPress, copy the connection key, and paste it in Settings → Ploma AI.

== Frequently Asked Questions ==

= Is it free? =

The plugin is free. Ploma, the service that writes the articles, gives every new site 2 free articles. After that, articles come with a monthly plan. You pay on ploma.in, never inside WordPress.

= Will it publish without my review? =

Only if you want it to. In Ploma you choose whether articles go live on their day or arrive as drafts for you to read first.

= Do my posts stay if I remove the plugin? =

Yes. Deleting the plugin removes only its settings. Every post it made, with its pictures and fields, stays on your site.

= Does it work with my SEO plugin? =

It fills the title and description fields of Yoast SEO, Rank Math and All in One SEO. With none of them, the post still gets its excerpt.

= What if a picture can't be downloaded? =

The post is still made without that picture. The rest of the article is not held back.

== External services ==

This plugin connects to Ploma (https://write.ploma.in), the service that writes the articles. It does not work without a Ploma account.

* When you click "Connect to Ploma", your browser opens write.ploma.in with your site's address (home URL) and the address of this plugin's settings page, so Ploma can send you back. After you pick the project, your site sends the one-time code it got back, with its address, to Ploma and receives the connection key.
* Every minute, through WordPress's scheduled tasks, and when you press "Check now", your site asks Ploma for articles waiting to be published. It sends your connection key and your site's address (home URL).
* For each article it saves, it tells Ploma the post's ID, its address, its edit address and whether it was published or saved as a draft, so Ploma can show you where the article is. If saving fails, it sends the error message.
* It downloads the article's pictures from write.ploma.in into your Media Library.

Nothing else is sent: no visitor data, and nothing about other plugins or users.

Ploma's [terms of service](https://www.ploma.in/terms) and [privacy policy](https://www.ploma.in/privacy).

== Screenshots ==

1. A Ploma article published as a WordPress post, with its featured image and key takeaways.
2. Settings → Ploma AI once connected: what each post shows, and the last check.
3. Ploma's content calendar: the articles planned for your site and the day each one goes out.
4. Topics Ploma found for your site, from your pages and your competitors'.

== Changelog ==

= 1.4.0 =
* FAQ structured data for every post with an FAQ section, also when the questions are part of the article itself (before, only when they were sent for their own field).

= 1.3.0 =
* Connect to Ploma: sign in and pick the project, and the connection key is saved for you. Pasting a key still works.

= 1.2.0 =
* Settings link on the Plugins screen, and a free-account start for sites without a key.
* Deleting the plugin removes its settings (your posts stay).
* FAQ structured data printed the WordPress way.
* A skipped picture is only logged when WP_DEBUG is on.

= 1.1.2 =
* Points at write.ploma.in.

= 1.1.1 =
* A featured picture that can't be downloaded is skipped instead of failing the post.

= 1.1.0 =
* FAQs and category.

== Upgrade Notice ==

= 1.3.0 =
Adds the Connect to Ploma button. Sites already connected keep working as they are.

= 1.2.0 =
Adds a Settings link and cleans up its settings when the plugin is deleted. No change to how posts are made.
