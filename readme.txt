=== AI Central Tools – Product Descriptions for WooCommerce ===
Contributors: aicentraltools
Tags: woocommerce, product description, ai, translation, wpml
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Product descriptions from your own product data, in your brand voice, translated for WPML and Polylang. Preview, apply, undo.

== Description ==

The add-on puts a **Generate description (AI Central Tools)** button on the product edit screen. One click writes:

* the product description, built from the product name, categories, attributes and short description, in the language you choose;
* a meta description of up to 160 characters, saved to Yoast SEO or Rank Math when you update the product. Without one of those two plugins no meta description is written, and none is paid for.

You see the new text next to the current one first (**Now** and **After Apply**). **Apply** puts it into the editor; nothing is saved until you click **Update**, so you can still edit it. The text it replaced is kept: **Undo** puts it back, and the side box lists the last five earlier descriptions with a **Restore** button.

= Brand voice =

Under **WooCommerce → AI Central Tools** pick a tone (friendly, professional, premium, playful, technical, plain and short) and describe in a sentence or two how your shop talks. It is saved once and used for every description, on the product screen and in bulk. It changes the wording, never the facts.

= Many products at once =

In **Products**, select products and choose **Generate descriptions (AI Central Tools)** in **Bulk actions**. The products are written in the background, a few at a time (with Action Scheduler, which WooCommerce includes, or WP-Cron). Each result waits as a **draft** under **WooCommerce → AI description drafts**; the live description does not change until you click **Apply** there, for one product or for all drafts at once.

* A draft that still has a **[verify: …]** mark (a claim the writer could not confirm from your product data) cannot be applied until you confirm or remove the claim.
* A product whose name, categories, attributes, short description, language and meta setting have not changed since its last applied or waiting draft is skipped without a paid call. Choose **Regenerate descriptions, also unchanged products** to write it again.
* When your account runs out of credits (or the key or plan stops working), the queue stops: finished drafts stay, and no more calls are made.
* The drafts page shows the current run while it works (done of total, drafts, applied, skipped, not written) and refreshes itself.
* A **Generate description (AI)** link under each product in the Products list queues that one product.
* **Apply automatically** (off by default, in the settings) puts bulk results live without the review step. A draft with a **[verify: …]** mark still waits for you, every replaced text is kept, and the drafts page lists what was applied in the run with an **Undo** button for each.

= Translations with WPML or Polylang =

When WPML or Polylang is active and products are translatable, the side box of an original product (the one in your default language) lists the shop's other languages:

* **A translation exists:** the translated description is written and waits as a draft on the translated product under **WooCommerce → AI description drafts**; the live text changes only when you apply it (or automatically, when that is on), and the text it replaces is kept for Undo.
* **No translation yet** (simple products): a new **draft** product is created in that language with the translated name, description and short description, the price, images, weight and dimensions, tax settings and the categories that already have a translation (no SKU or stock), and it is linked to the original in WPML or Polylang. Publish it when you are happy with it.
* **No translation yet** (variable and other product types): create the translation in WPML or Polylang first, then translate again.

The bulk action **Translate descriptions to the other languages (AI Central Tools)** does the same for many products in the background. An original whose description has not changed since its last translation is skipped without a paid call. Each language is one API call.

= What you need =

An AI Central Tools account (aicentraltools.com) and an API key from your account page (API keys). The add-on works with:

* **The Pro plan or higher.** Each description, and each meta description, uses the credits shown at aicentraltools.com/api/.
* **Or a description pack, when packs are on sale.** One description per product, its meta description included, paid once, no expiry and no subscription; a pack holder can create an API key on the account page. Whether packs are on sale now is shown at aicentraltools.com/api/.

A run that fails costs nothing: the description (or the credits) comes back. A product with too few facts for a description without guessing is not written, nothing is taken, and the add-on tells you which facts to add.

The settings page shows what your key can do: the plan, the descriptions left in your packs and, on Pro, the credits.

Translations use the Pro plan's credits (one call per language). There is no free tier in the plugin: the API key needs the Pro plan or a description pack.

== External services ==

This plugin connects to the AI Central Tools API, a paid service run by AI Central Tools (https://aicentraltools.com/), to write the texts. Without it the plugin does nothing.

* **When:** only when a shop user with permission to edit the product clicks **Generate description (AI Central Tools)** or **Translate**, the **Generate description (AI)** link in the Products list, or one of the plugin's bulk actions on the Products list; the products chosen that way are then sent in the background, a few at a time, until the queue is done. Also when a shop manager saves a new API key or clicks **Check my account** on the settings page: then only the key is sent, to read what the account can do. There is no tracking and no data is sent on activation or on any other page.
* **What is sent:** for a description: the product name, its category names, its attribute names and values, the short description, the chosen output language, the tone and brand voice text from the settings, and your API key (in the Authorization header). For a translation: the saved product description, and for a new translated product also its name and short description, with the source and target language. No customer, order or user data.
* **Where:** `https://aicentraltools.com/wp-json/aict/v1/api/tools/product-description-generator/run` and, on the Pro plan when "Meta description" is on and Yoast SEO or Rank Math is active, `https://aicentraltools.com/wp-json/aict/v1/api/tools/seo-meta-description-generator/run`. Translations go to `https://aicentraltools.com/wp-json/aict/v1/api/translate`. The account check reads `https://aicentraltools.com/wp-json/aict/v1/api/me`.
* **What comes back:** the generated or translated text, and the descriptions or credits left in your account.

Terms of service: https://aicentraltools.com/terms-of-service/
Privacy policy: https://aicentraltools.com/privacy-policy/

== Installation ==

1. Upload the zip in Plugins → Add New → Upload Plugin and activate it. WooCommerce must be active.
2. Go to WooCommerce → AI Central Tools, paste your API key and pick the language.
3. Open a product and click **Generate description (AI Central Tools)** in the side box.

== Frequently Asked Questions ==

= Do I need a subscription? =

You need the Pro plan, or a description pack when packs are on sale on aicentraltools.com (no subscription: each product written takes one description from the pack, meta description included). With either, create an API key on your account page and paste it into WooCommerce → AI Central Tools.

= What does a product cost when the text is not good enough? =

Nothing when the run fails or the product has too few facts. A description with a **[verify: …]** mark is held for your check; it was written, so it counts.

= Where is my API key stored? =

In the WordPress options table of your site. The settings page never shows it again; enter "-" to remove it.

= Does it work with the block-based product editor? =

The side box works on the classic product edit screen that WooCommerce uses by default, and with the block editor (Gutenberg) when it is turned on for products. In WooCommerce's new product form (Products → Add New with the "new product editor" feature) there is no side box: use the **Generate description (AI)** link in the Products list or the bulk actions; the results wait under WooCommerce → AI description drafts.

= Can I undo a description? =

Yes. Every time the plugin replaces a description (Apply and Update, a bulk draft, a translation, Apply automatically, Restore) the text before it is kept. The side box lists the last five with **Restore**; the drafts page has **Undo** for the products applied in the current run. Products have no WordPress revisions, so this history is the plugin's own (post meta `_aict_woo_history`, removed on uninstall).

= Which translation plugins are supported? =

WPML (with WooCommerce Multilingual) and Polylang (with Polylang for WooCommerce, or any setup where products are translatable). Only the original product is translated; the translated product must be in a language AI Central Tools writes (21 languages, see aicentraltools.com).

= Is there a free tier? =

Not in the plugin. The API key needs the Pro plan or a description pack (when packs are on sale).

== Screenshots ==

1. The product edit screen. One click on Generate description (AI Central Tools) writes the description from the product name, categories, attributes and short description, and a meta description next to it. Nothing is saved until you click Update.
2. The settings page under WooCommerce → AI Central Tools. The saved API key is shown masked; you also pick the output language and turn the meta description on or off.
3. Bulk generation. Descriptions for products picked in Bulk actions wait as drafts under WooCommerce → AI description drafts until you apply them, one at a time or all at once.

== Changelog ==

= 2.0.2 =
* The link to your AI Central Tools account on the settings page now says it comes from this add-on (utm_source=woo-plugin), so we can see which signups start in WooCommerce. No data from your shop is sent.
* Quality score: fewer false "claim not supported" hints on Czech and Slovak words.
* Groundwork for a single, dismissible request for a WordPress.org review (not shown in this version); uninstall also removes its option.

= 2.0.1 =
* Quality score in the preview: the new description gets a score from 0 to 100 with up to three concrete hints (too short, the product name or an attribute is missing, a claim the product data does not support, no paragraphs, meta description length). Computed in WordPress, the same checks as on aicentraltools.com; no extra call and no credit.

= 2.0.0 =
* Preview before Apply: the new text next to the current one. The text it replaces is kept; **Undo** and **Restore** (last five) put it back.
* Brand voice: a tone and one or two sentences about how the shop talks, saved once and used for every description.
* Bulk: progress of the current run on the drafts page (refreshes itself), a per-product **Generate description (AI)** link in the Products list, and **Apply automatically** (off by default; [verify] drafts still wait; Undo per product).
* Translations with WPML or Polylang: from the product screen or a bulk action. An existing translation gets a draft; a missing one of a simple product becomes a new draft product linked to the original. Unchanged originals are skipped without a call.
* Block editor (Gutenberg) support for the side box.
* Ukrainian translation; all 18 translations updated (machine-translated).

= 1.2.1 =
* The texts say what is true today: the Pro plan, or a description pack when packs are on sale.

= 1.2.0 =
* Works with a description pack (when packs are on sale): no Pro plan needed. Each product takes one description from the pack, and the meta description comes with it in the same call.
* The settings page says what the saved key can do (plan, descriptions left, credits) right after you save it, and again on **Check my account**.
* After a generation the side box shows the descriptions left in your packs (or the credits on Pro).
* An account with neither a pack nor Pro gets a clear message (where to buy a pack while packs are on sale, otherwise the plan), and the bulk queue stops instead of trying every product.

= 1.1.2 =
* A long short description is sent cut at its last full sentence (up to 1,200 characters), never in the middle of a word, so the writer cannot finish a half word with a fact the product does not have.
* When a product has too few facts for a description without guessing, the message says which facts to add.

= 1.1.1 =
* The meta description is written (and paid for) only when Yoast SEO or Rank Math is active to save it; the settings page says so when neither is.
* A placeholder the writer left in the text, such as "[Please add …]" or "[Doplňte prosím …]", is held for your check like a [verify: …] mark, so it cannot be published.
* When the API reply carries the description on its own (without notes) and the missing facts, the plugin uses those.
* The reason a bulk queue stopped is shown in each reader's own language.
* Tags are stripped with wp_strip_all_tags(); uninstall uses prefixed variable names; Russian: "Метаописание".

= 1.1.0 =
* Bulk generation: a Products-list bulk action queues the selected products and writes their descriptions in the background (Action Scheduler or WP-Cron, three products per run).
* Results are drafts for review under WooCommerce → AI description drafts: apply one or all, edit first, or discard. The live description is never overwritten without your click.
* Drafts with a [verify: …] mark cannot be applied; "Apply all" leaves them and counts them.
* Products with unchanged inputs since their last applied or waiting draft are skipped, with no paid call; a "Regenerate" bulk action overrides that.
* The queue stops on a fatal API error (no credits, wrong key, plan) and keeps the drafts already written.
* Translations for 17 languages: Arabic, Chinese (Simplified), Czech, Dutch, French, German, Hindi, Italian, Japanese, Korean, Polish, Portuguese (Brazil), Portuguese (Portugal), Russian, Spanish, Swedish and Turkish.
* A [verify: …] mark is also recognised in its French, Italian, Dutch, Swedish, Turkish and Russian wording, so those drafts are held for your check too.

= 1.0.2 =
* Only the description itself goes into the product: working sections the writer may add (SEO keywords, sensory triggers, cross-sell ideas, platform tips, a title line) are left out.

= 1.0.1 =
* Readme: an External services section that lists what is sent, when and where; Requires at least 6.5 (the Requires Plugins header needs it).
* The "[Add if true: ...]" note of the facts-only writer is shown next to the button, never put into the description.
* The meta description is written from the product facts only.

= 1.0.0 =
* First version: description + meta description from the product edit screen; Yoast SEO and Rank Math meta fields.
