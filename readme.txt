=== OrchaSync – Data Sync, Migration & Automation ===
Contributors: milankyada
Tags: data sync, migration, automation, offload media, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync, migrate and automate data and files between WordPress, WooCommerce and any app, database, ERP, CRM or cloud storage, without code.

== Description ==

Whenever data or files need to move, OrchaSync moves them. It connects your WordPress site to [OrchaSync](https://orchasync.com), a no-code platform for syncing, migrating and automating data between the systems a business runs on: stores, marketplaces, ERPs, CRMs, databases, cloud storage and any app with an API.

The plugin tells OrchaSync what happens on your site. The workflows you build in OrchaSync (visually, or from ready-made templates) decide where it goes, how it is mapped and what happens next.

**What people use it for**

* **Offload and migrate media**: serve the media library from Amazon S3 or Cloudflare R2, move it between storages, or back it up.
* **Keep systems in sync**: WooCommerce orders, products, customers and stock with ERPs, accounting, other stores and marketplaces such as Shopify, BigCommerce and Amazon, in one direction or both.
* **Move data out of WordPress**: posts, pages, custom post types, users and form entries into a CRM such as Salesforce, a database, or any app with an API.
* **Migrate between platforms**: copy catalogues, customers and orders from one store or system to another, then keep them in step while you switch.
* **Automate the busywork**: trigger a workflow on any event (new order, new lead, new upload, your own custom event) and send it to any API or webhook.

= Media in the cloud =

Serve your media library from storage you own: Amazon S3, Cloudflare R2, DigitalOcean Spaces, Wasabi, MinIO or any other S3-compatible storage.

* **Every size is checked first.** Each image and all of its sizes are copied and confirmed before your site starts loading them from the cloud.
* **Nothing in your database is rewritten.** Addresses are swapped as pages are shown, so switching back to "This site" undoes everything at once.
* **Move your existing library** in the background, with pause, resume, retry and a list of anything that didn't copy and why.
* **Choose what goes.** See every item and its status, filter and search, and copy, keep on the site, or allow items back in the cloud, one by one or in bulk, also from the Media Library.
* **Free up disk space** by removing local copies of the items you pick, after each cloud copy is checked again. Bring them back any time.
* **Move to another storage** image by image, without downtime, or **move everything back to your site** when you're done with the cloud.
* **Page builders** such as Elementor and Divi are covered by an optional pass that swaps any remaining link to a confirmed file (WordPress 6.9 or later; on earlier versions, links in post content are still swapped).

= Sync and move your site's data anywhere =

* **Form entries** from Contact Form 7, WPForms and Gravity Forms to a CRM such as Salesforce, a database or any other workflow, for all forms or only the ones you choose.
* **Users and members** to your CRM, a database or any app with an API when they register or change.
* **Posts, pages and custom post types**, with their custom fields and ACF fields, to another system when they are published, updated or deleted.
* **Media** added, changed or deleted, to back it up or process it elsewhere.
* **Your own events**, with one line of PHP from your theme or plugin.

= Sync and migrate your store (with WooCommerce) =

* **Orders** to your ERP or accounting system, Shopify, BigCommerce, Amazon or a database when they are created, change status, are updated or are refunded. The record created in the other system, with its number and link, is shown on the order.
* **Products** (simple and variable, with every variation's price, stock and image) to other sales channels whenever they change.
* **Stock changes** to keep every channel in step.
* **Store migrations**: move products, customers and orders to or from another platform through OrchaSync, and keep both in step until you switch over.
* **External ID fields** on products, variations, categories, customers and orders, so records stay matched between systems.
* Re-sync and force-sync buttons on each order. Compatible with High-Performance Order Storage (HPOS).

= You stay in control =

* **Every event has its own checkbox**, and all are off until you tick them.
* **Logs** show every request and what OrchaSync answered, with search and automatic cleanup.
* **Optional failure emails** tell you when something doesn't sync, right away or as a daily summary.
* **Fast pages.** Events are sent in the background, so saving a post or placing an order is never slowed down.
* **Signed requests** (HMAC-SHA256), in both directions.

= What you need =

An OrchaSync account. OrchaSync is a paid service with a free trial; moving your existing media library to the cloud is free. The plugin itself is free and has no locked features. Guides for common setups are at [docs.orchasync.com](https://docs.orchasync.com).

== External services ==

This plugin is an interface to **OrchaSync**, an external service. It sends nothing until you enter an OrchaSync listener address in **OrchaSync → Settings** and turn on at least one event, or set up Media in the cloud.

**What is sent to OrchaSync, and when**

Data goes only to the listener address you enter (an address on orchasync.com), only for the events you turn on, at the moment each event happens on your site:

* Media: the file's address, name, title, caption, alternative text, description, type, size and dimensions.
* Posts, pages and custom post types: title, content, excerpt, address, author name, categories, tags, featured image address, custom fields and ACF fields.
* Users: user name, email, first and last name, display name, website and roles.
* Forms: the form's name and the fields the visitor filled in.
* WooCommerce orders: the customer, billing and shipping addresses, items, totals, status and refunds.
* WooCommerce products and stock: names, descriptions, SKUs, prices, stock, attributes, variations, image addresses, categories, tags, weight and dimensions.
* Media in the cloud: the address, size and folder of each file to copy to your storage, when you move media or upload new media with copying turned on.
* When you click **Test Connection**: your site's address and the time.

Every request includes your site's address. OrchaSync processes this data on your behalf, as set up in your OrchaSync account, and sends it on to the systems you connect there.

* OrchaSync terms of service: https://orchasync.com/terms
* OrchaSync privacy policy: https://orchasync.com/privacy

**What OrchaSync sends back**

OrchaSync can call your site at its REST API, authenticated with a webhook token you can regenerate at any time: the cloud address of each copied media file, and on WooCommerce stores, the number and link of records created for orders and external IDs for products, categories and customers.

**Your own cloud storage**

When Media in the cloud is on, the plugin checks files in the storage you connected in OrchaSync (for example your Amazon S3 or Cloudflare R2 bucket) at their public addresses: a quick check that a copy exists and has the right size before your site uses it or before a local copy is removed, and a download when you bring local copies back. No other data is sent to your storage provider by the plugin. Your provider's own terms and privacy policy apply, for example Amazon Web Services (https://aws.amazon.com/service-terms/, https://aws.amazon.com/privacy/) or Cloudflare (https://www.cloudflare.com/website-terms/, https://www.cloudflare.com/privacypolicy/).

== Installation ==

1. In WordPress, go to **Plugins → Add New**, search for **OrchaSync**, then install and activate it.
2. Sign up at https://orchasync.com, open **Listeners** and create one. Copy its address and token.
3. In WordPress, open **OrchaSync → Settings**. Paste the listener address and token, tick the events to send, and click **Save Settings**.
4. Click **Test Connection**.
5. In OrchaSync, build a workflow for each event, or start from a template.

**Media in the cloud:** in OrchaSync, connect your storage and add the WordPress media template. Then open **OrchaSync → Media in the cloud** in WordPress and follow the steps.

== Frequently Asked Questions ==

= What can I connect WordPress to? =

Anything OrchaSync connects to: Shopify, BigCommerce, Amazon, WooCommerce stores, ERP and accounting systems, CRMs such as Salesforce, PostgreSQL and MySQL databases, Amazon S3, Cloudflare R2 and other S3-compatible storage, and any other app through its API or a webhook.

= Can I migrate data from one system to another? =

Yes. OrchaSync copies records such as products, customers and orders from one system to another and maps the fields on the way, then can keep both in step while you switch over. For media, the plugin moves your existing library to your cloud storage (free), between storages, or back to your site.

= Do I need WooCommerce? =

No. Media in the cloud, posts, users, forms and your own events work on any WordPress site. Order, product and stock features appear when WooCommerce is active.

= Do I need an OrchaSync account? =

Yes. The plugin sends events to OrchaSync, which moves them to your other systems and copies your media to your storage. There is a free trial.

= Which cloud storage can I use? =

Amazon S3, Cloudflare R2, DigitalOcean Spaces, Wasabi, MinIO and any other S3-compatible storage. Files must be reachable at a public address (a public bucket, a custom domain or a CDN in front of it).

= Will my images break if I stop using the cloud? =

No. Your database is never rewritten. Set **Serve media from** to **This site** and every address points to your server again. If you removed local copies, **Move back to this site** downloads them first and only switches once nothing is missing.

= Will this slow my site down? =

No. Events are sent in the background through Action Scheduler (when available, for example with WooCommerce) or WP-Cron. On sites with very little traffic, WP-Cron runs when someone visits; set up a real cron job if events must go out right away.

= Can I send my own events? =

Yes, from your theme or plugin: `do_action( 'orchasync_send_event', 'booking.created', [ 'id' => 42 ] );`. You can change any event's data before it is sent with the `orchasync_event_payload` filter.

= Where can I see what was sent? =

**OrchaSync → Logs** lists every request and OrchaSync's answer.

= What happens when I delete the plugin? =

Its settings and request logs are removed. External IDs saved on your records are kept, and so is the list of media files in the cloud, so nothing is lost if you install it again.

== Screenshots ==

1. Settings: the webhook token OrchaSync uses to reach your site, and a connection test.
2. Settings: tick only the events you want to send, per post type, media, users and forms.
3. Media in the cloud: status, copying of new uploads, and where media is served from.
4. Your media: every item with its status, filters, search and bulk actions.
5. Move to another storage: copy everything to a new bucket with no downtime.
6. Logs: every request and what OrchaSync answered.
7. Events: every event the plugin can send, when it is sent and what it contains.

== Changelog ==

= 3.0.0 =
* Renamed to OrchaSync for the WordPress.org plugin directory. Settings, logs, External IDs and Media in the cloud carry over automatically when you activate it; the earlier copy ("OrchaSync for WordPress") is switched off so nothing is sent twice.
* Developer names now start with orchasync_ (for example the orchasync_sync_failed and orchasync_sync_succeeded actions). The External ID field is orchasync_internal_id; requests that still send wcn_internal_id keep working.
* Admin pages load their scripts and styles as files instead of inline code.
* Every form on the External ID fields is checked with its own security token.
* The settings page is titled OrchaSync, and the plugin is described for what it does: syncing, migrating and automating data and files with any system.
* Linked records on orders are stored under neutral names; earlier ones carry over. Orders now send the line item's External ID only as external_id and the linked record only as external_record (the older duplicate field names are gone: update any OrchaSync mapping that still uses them).
* Bringing local copies back uses the WordPress file system.
* Every database query is prepared, table names included, so 3.0 needs WordPress 6.2 or later.
* Cloud addresses written into pages are escaped for where they go, including inside page builders' JSON settings.

= 2.7.1 =
* Media in the cloud is now in tabs: Overview, Your media, Move to another storage, Free up space, Move back to this site.
* Your media: every item with its status, filters and search, and actions to copy, keep on this site or allow in the cloud again. Also in the Media Library list view.
* Move back to this site: downloads removed local files first and switches only once nothing is missing; can delete the cloud copies.
* Page numbers on long lists.
* Fix: Bring local copies back no longer gets stuck on a file it can't download.

= 2.7.0 =
* New: Media in the cloud. Serve your media library from Amazon S3, Cloudflare R2 or other S3-compatible storage, with every size checked first and nothing in the database changed.
* Move your existing library in the background, copy to a new storage, and free up space.

= 2.6.0 =
* New order event for refunds, in full or in part.

= 2.5.0 =
* Optional failure emails, right away or as a daily summary.

= 2.4.0 =
* Every post type has its own events, with custom fields and ACF fields. Each form plugin has its own event.

= 2.0.0 =
* Works on any WordPress site, with media, post, user and form events and your own events. WooCommerce features load when WooCommerce is active.

== Upgrade Notice ==

= 3.0.0 =
Renamed for the WordPress.org directory. Activate it before deleting the earlier copy: your settings and data carry over on activation. Developers: hooks now start with orchasync_ instead of wcn_.
