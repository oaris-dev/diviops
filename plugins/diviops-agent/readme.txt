=== DiviOps Agent ===
Contributors: diviops
Tags: divi, mcp, ai, rest-api, site-builder
Requires at least: 6.5
Tested up to: 7.2
Stable tag: 1.5.66
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your AI assistant to WordPress to build and maintain native Divi 5 sites. Requires the separate DiviOps MCP server.

== Description ==

Build a Divi 5 page with Claude Code, Codex, Claude Desktop or another compatible MCP client. You can keep editing the native modules in the Divi Visual Builder.

* **On your WordPress site**, activate DiviOps Agent with Divi 5. The plugin handles authenticated requests from the MCP server. Divi is required and sold separately.
* **On your computer**, install the DiviOps MCP server separately. Configure it in your AI client with your site URL, WordPress username and Application Password.
* **In your AI client**, add the DiviOps skills where supported. They guide your agent through tasks such as building a page and checking its layout.

DiviOps is in public beta. [Follow the setup guide](https://diviops.com/docs/) to check the connection and confirm which site your agent can access before editing.

= What you can do with Free =

* Build and update native Divi pages that remain editable in the Visual Builder.
* Inspect module schemas and validate block structures before applying supported changes.
* Reuse your design system: inspect presets and variables, and compose supported group presets into module presets.
* Reduce preset clutter: preview an exact selection of unused presets for removal, with fresh reference checks before applying the change.
* Refine supported page backgrounds and manage named blocks of site-wide Custom CSS while preserving unrelated settings.
* Review and update a page's SEO title and description with supported Rank Math or The SEO Framework setups, including supported recovery and operation-outcome checks.
* Work with supported Divi Library and Theme Builder operations.
* Inspect site capabilities, diagnose the connected setup and use supported guarded layout restores. Layout snapshots are not full-site backups.

Available operations depend on your installed versions, WordPress permissions and the capabilities reported by the connected site. A successful structural check does not replace a visual review. Preset reference checks have bounded coverage; review uncertain or incomplete results before removing anything.

For the SEO text and recovery workflow, use Free Agent 1.5.43 or later with a compatible MCP server (1.5.72 or later). Bounded native evidence covers The SEO Framework 5.1.4 and Rank Math 1.0.279/1.0.280; separate SCF text-field evidence covers 6.9.4, 6.9.5 and 6.9.11. The 6.9.11 write used a non-sensitive field registered by the owner for the whole post type. Evidence is limited to the recorded fixtures, not arbitrary extensions or other editors. Single-page SEO work remains Free. Research and analytics come from separate tools connected to your AI client.

= Bring your project context =

Keep your audience, page goals, design references and review steps in your AI client's project documentation. Use the DiviOps authoring skills alongside that context to guide repeatable workflows. The WordPress plugin does not store or manage those client-side documents.

= Check your connection =

The WordPress dashboard shows installed components and their status. It cannot confirm a live connection. In your AI client, ask your agent which WordPress site it can access.

Start with a staging site, ask the agent to inspect before editing, and review the result before publishing.

[Real workflows](https://diviops.com/use-cases/)

= Free and optional Pro =

With Free, you can build and edit native Divi pages, headers and footers on your site, update one page’s SEO at a time with a supported provider, and export a design and inspect its destination.

[DiviOps Pro](https://diviops.com/diviops-pro/) is a separate, optional add-on. [See pricing](https://diviops.com/pricing/).

* **Header and footer transfers:** Pro checks and applies a reviewed design from one site to an existing Theme Builder header or footer on another site.
* **SEO batches:** With a supported SEO provider, Pro lets you review title and description changes for 1 to 20 selected published pages, then applies the approved changes one page at a time, checking each result and stopping on conflicts or uncertain outcomes.
* **Product campaigns:** Pro connects a Divi campaign page to a supported FluentCart product using FluentCart, FluentCart Pro, the FluentCart Divi Modules add-on and compatible presets.

Installing this plugin does not enable every DiviOps tool. The capability handshake identifies what the connected site supports.

Divi is a registered trademark of Elegant Themes, Inc. DiviOps Agent is not affiliated with or endorsed by Elegant Themes.

= External services and authentication =

DiviOps Agent is a WordPress REST bridge. Normal Free plugin runtime does not require the plugin to contact DiviOps servers.

To use the plugin, you run the separately distributed `@diviops/mcp-server` package, which is published through npm. Depending on your installation method, `npx` or npm may download that package from the npm registry. The MCP server then connects to your WordPress site with WordPress Application Password authentication.

Relevant external service:

* Service: npm registry, used to distribute `@diviops/mcp-server`
* Package: https://www.npmjs.com/package/@diviops/mcp-server
* Terms: https://www.npmjs.com/policies/terms

Do not paste Application Passwords, license keys, access tokens, cookies, or other secrets into issue comments, documentation examples, screenshots, or repository files. Keep credentials in your AI client's local MCP configuration or environment variables.

= Privacy =

The plugin does not add analytics or tracking. It exposes authenticated REST endpoints on your WordPress site. What data is read or written depends on the MCP tools you choose to run, your WordPress user's permissions, and the installed DiviOps plugin capabilities.

== Installation ==

1. Install **DiviOps Agent** from **Plugins > Add New**, or upload `diviops-agent.zip`.
2. Activate **DiviOps Agent** and confirm Divi 5 is active on the site.
3. Create a WordPress Application Password from **Users > Profile > Application Passwords**.
4. Configure the separately installed DiviOps MCP server in your compatible AI client with your site URL, WordPress username and Application Password.
5. Follow the setup guide to add the DiviOps authoring skills where supported, then ask your agent to inspect the site's capabilities before editing.

See the [DiviOps setup guide](https://diviops.com/docs/) for client configuration and connection checks.

== Frequently Asked Questions ==

= Can I use Codex or Claude? =

Yes. The DiviOps MCP server connects compatible clients including Codex, Claude Code and Claude Desktop to this plugin. Client configuration and client access are separate from the WordPress plugin.

= Do I need to enable Divi MCP? =

No. DiviOps is independent of Elegant Themes and uses its own MCP server. If both connections are active, let only one edit a page or shared presets at a time. Finish or cancel pending changes and reload before switching.

= Does this plugin work without the DiviOps MCP server? =

The plugin can be installed and its dashboard inspected independently, but the AI workflow requires the separately installed MCP server and a compatible AI client.

= Does this plugin require Divi? =

Divi layouts require active Divi 5. Use Free Agent 1.5.66 with MCP Server 1.5.90. On WordPress 6.5 to 7.2 without active Divi, you can now change the text of one plain heading or paragraph on an existing block-editor page. This is an early preview. You see the proposed change and confirm it before anything is saved. Inspect selected site content and create new drafts with headings, paragraphs, lists, groups, columns, buttons and images from your Media Library. Choose a heading or paragraph at the top level or inside groups and columns. Text with links, bold or other formatting, locked blocks, bound blocks and synced patterns cannot be edited. Edits to published pages go live immediately. DiviOps keeps a recovery revision with the previous content. If your site uses a page cache or CDN, check the public page after editing. Clear that cache if the old text still appears.

= Can I still edit the result in Divi? =

Native Divi modules remain editable in the Visual Builder. Review your agent's output on staging, including responsive layouts, before publishing.

= How are permissions handled? =

All endpoints require WordPress Application Password authentication. Read endpoints generally require `edit_posts`, write endpoints generally require `edit_pages`, and administrative surfaces such as preset and variable management require `manage_options`. Content creation and status changes additionally require the mapped create/publish capabilities for the affected post type.

= Is every DiviOps MCP tool included in this Free plugin? =

No. Free includes the core site-authoring bridge described above. Selected advanced workflows require separate Pro components. The MCP server checks the capability handshake for the connected site.

== Screenshots ==

1. Setup steps and a successful connection check in Codex CLI. Divi 5 is required. Install the DiviOps MCP server separately.
2. An agent-authored page open in the Divi 5 Visual Builder, with the native Heading module content controls available for continued editing. Divi is a separate required product.
3. An agent-built draft in Divi 5 Visual Builder. Layers shows the Studio visit section, row, column, Text and Heading modules. Divi and the MCP server are installed separately.
4. The Free dashboard shows setup steps, installed components and what the optional Pro add-on offers.

== Changelog ==

= 1.5.66 =

* See old and new wording before replacing a whole Divi page, including separate tablet and phone texts. Uncertain pairs are marked “likely match”.
* Preview and undo content changes to ordinary Divi Library items using backups made with this version or later. Shared items and older backups are excluded.
* If another plugin embeds a library item on a page, check that page after undo. By default, DiviOps does not refresh embedding pages.
* Better compatibility with newer PHP versions.

Both features require Free Agent 1.5.66 and MCP Server 1.5.90 together. If your client uses npx, set the server command to `npx -y --package @diviops/mcp-server@1.5.90 diviops-mcp`. Keep your existing connection settings and restart the client.

= 1.5.65 =

Important fix: on pages with global modules, choosing a module by its position could change a different module on the same page. Update before making further edits like this. If something changed unexpectedly, compare the page with an earlier revision.

Confirmed in 1.5.64. Earlier versions may be affected too.

* Free Agent 1.5.65 fixes a problem on WordPress 7.2 where an agent could list a module but fail to find it again after a nested section. If the page markup is ambiguous, DiviOps stops instead of guessing.
* Backup previews, write results and snapshot lists now tell you when DiviOps cannot restore a snapshot. This also applies to older Divi Library snapshots. Keep a separate backup before editing those layouts.
* Global Divi modules are checked against the library item and the version stored in the module’s local settings.
* The setup guide explains when to use each connection and what to do if older presets block an edit.

= 1.5.64 =

* Use Free Agent 1.5.64 with MCP Server 1.5.89. On WordPress 6.5 to 7.2 without active Divi, you can now change the text of one plain heading or paragraph on an existing block-editor page. This is an early preview. You see the proposed change and confirm it before anything is saved.
* Edits to published pages go live immediately. DiviOps keeps a recovery revision with the previous content.
* Choose a heading or paragraph at the top level or inside groups and columns. Text with links, bold or other formatting, locked blocks, bound blocks and synced patterns cannot be edited.
* If your site uses a page cache or CDN, check the public page after editing. Clear that cache if the old text still appears.
* The Overview page now has a setup prompt you can copy into your AI agent. Enter your Application Password privately in your client.

= 1.5.63 =

* Pair MCP Server 1.5.88 with Free Agent 1.5.63. WordPress without Divi is still an early preview on WordPress 6.5 to 7.2. Inspect selected site content and create new drafts with headings, paragraphs, lists, groups, columns, buttons and images from your Media Library. Review the content, button destinations and image choices before saving. Existing pages stay untouched.
* With theme layout enabled, only large landscape photos can become wide, and only if your theme supports it. The preview explains which images stay at their normal alignment and why. Where available, your theme’s own spacing presets add room between sections.

= 1.5.62 =

* Pair MCP Server 1.5.87 with Free Agent 1.5.62. WordPress without Divi is available as an early preview on WordPress 6.5 to 7.2. With the core block editor, you can inspect selected site content and create new drafts with headings, paragraphs and lists only. Review the proposed content and confirm the site before saving. Existing pages stay untouched.
* When Divi would discard a setting during a page save, DiviOps identifies the affected attribute before writing.
* Administrators can check older preset dates through a read-only REST endpoint. The report makes no changes and is not an MCP tool. Creating new presets requires 64-bit PHP.

= 1.5.61 =

* New presets use a date format that Divi’s own MCP accepts. On Divi 5.21 and later, Divi handles price filter permissions. DiviOps keeps its workaround for Divi 5.10 through 5.20.
* Presets created by earlier DiviOps versions may store their dates in a number format that Divi's own MCP does not accept. This can block preset edits through Divi's MCP for that module type. Your presets and pages are not damaged. New presets are not affected.

= 1.5.60 =

* The text writer now supports Secure Custom Fields (SCF) 6.9.11. The site owner must first [allow the field](https://github.com/oaris-dev/diviops/blob/main/SETUP.md#scf-field-permissions). This applies to every post of that type. Use it only for non-sensitive fields.

= 1.5.59 =

* The dashboard now explains what you can do with the optional Pro add-on and links to details and pricing.

= 1.5.58 =

* Updated how DiviOps checks page background references and clears generated Divi files after edits for compatibility with WordPress Plugin Check.

= 1.5.57 =

* Button validation now checks the assigned preset before warning about the hover arrow. If it cannot read the preset, it tells you which setting to check.
* Validation now identifies a misplaced layer label and shows where to put it so it appears in the Visual Builder.
* The WordPress Plugins screen now describes how the separate DiviOps MCP server connects your AI assistant to your site.

= 1.5.56 =

* DiviOps now blocks a normal delete when a Divi 5.20 mode still uses the color or variable. The conflict identifies the variable and mode that use it.
* Editing an existing variable keeps its position and archived status. On Divi 5.20, changing its base value also updates its default mode and leaves other modes in place.

= 1.5.55 =

* Editing a post now clears its generated Divi CSS from the cache directory configured for that site.
* If a page uses a global color for its content area or section background, normal deletion stops and identifies the page and setting.

= 1.5.54 =

* Preserves serialized CSS and Code strings during cross-site layout export while continuing to redact sensitive paths and URL credentials.
* If you transferred a header or footer with an earlier version and its CSS uses `content:""`, transfer it again with the fixed build.

= 1.5.53 =

* Reports FluentCart activation on Free sites, including network activation on multisite. Includes the FluentCart version when available.

= 1.5.52 =

* For canvas content replacement, the Agent can compare the reviewed checksum with fresh saved content on dry run and apply. A stale or unreadable record stops the request before it writes. Permissions and calls that omit the checksum retain their existing behavior. A concurrent edit can still occur between comparison and save.

= 1.5.51 =

* Shows whether a saved Slot shell and its immediate children come from the shared definition or the selected page instance. Specify the instance when several share the same definition. WordPress checks access to both records.
* Inspect the saved shell and ordered children of a Divi component Slot. In Divi 5.19.1, Builder Ask can use the read-only preview after first-use trust approval. For MCP clients, pair with DiviOps MCP Server 1.5.77.

= 1.5.50 =

* Adds optional reviewed-content checksum guards to module and Theme Builder layout updates. Stale content, including same-length edits, refuses before backup or mutation; omission retains the legacy contract.
* Preserves authorization, serialization, scoped recovery and unrelated module content. This is optimistic compare-before-write, not an atomic lock; later concurrent writes can still race.
* Pair with MCP 1.5.76 and reconnect after supported updates. Existing client and runtime qualification limits remain unchanged.

= 1.5.49 =

* Reports nonempty module updates whose requested values are already stored as no-ops, without another write, cache invalidation or snapshot.
* Reports recovery as restored only when restoration is verified; an unverified restore remains a failed write. Existing permission, validation and recovery safeguards remain unchanged.
* This is a reporting correction. The historical distinct-value persistence discrepancy remains unresolved; no additional native or client qualification is claimed.

= 1.5.48 =

* Adds a First steps dashboard section for connecting an AI client, loading the authoring skills and reviewing a first native Divi page.
* Keeps connection and skill setup in the AI client; the dashboard does not claim an active MCP connection or completed onboarding. Existing permissions and provider version gates are unchanged.

= 1.5.47 =

* Adds permission-checked inspection of four literal Rank Math storage keys for one editable page, separate from computed SEO and inherited defaults.
* Distinguishes missing from empty values and refuses duplicate, oversized or unsupported storage without a partial result. Serialized values remain untrusted text, not recovery evidence or retry permission.
* Preserves existing exact-version gates for semantic reads, previews, writes and recovery. No automatic fallback or override; SCF and TSF behavior is unchanged.
* Pair with MCP 1.5.74 and restart/reconnect the client. Bounded native inspector checks passed with Rank Math 1.0.280 on WordPress 7.1, PHP 8.3.35 and Divi 5.13.1; other versions and environments are not covered by that native result.

= 1.5.46 =

* Displays the optional Free companion as DiviOps Visuals in the addon card, keeping its existing installation identity.
* Preserves existing capabilities, permissions and recovery behavior. The label change does not install or update the companion.

= 1.5.45 =

* Centralizes exact reviewed Rank Math and SCF version support and reports why a provider is unavailable, distinguishing unreviewed versions from inactive identity or missing APIs/setup.
* Aligns bounded verification evidence for Rank Math 1.0.279/1.0.280 and SCF 6.9.4/6.9.5. These are the existing supported sets; no future-version range or bypass is added.
* Preserves permission, checksum, version-drift and recovery guards. Provider-backed reads and previews remain blocked on unreviewed versions. TSF behavior is unchanged.

= 1.5.44 =

* Exact-set preset cleanup now accepts present SQL NULL metadata as known-empty evidence without changing stored values. Missing fields, invalid identities, references, defaults, stale checksums and scan limits still refuse.
* Includes source-reviewed support for SCF 6.9.5 and Rank Math 1.0.280 alongside the existing supported versions. Rank Math recovery remains bound to its original provider version; cross-version restore stops for inspection.

= 1.5.43 =

* Adds persistent conditional recovery for supported The SEO Framework title and description edits, preserving existing indexing behavior.
* Adds exact operation-outcome lookup for TSF and Rank Math text changes. Single-page authoring, validation and recovery remain Free; uncertain outcomes and conflicting later edits stop instead of being overwritten.
* Native saves, frontend text, conditional recovery and interruption checks passed for TSF 5.1.4 and Rank Math 1.0.279 in the Classic editor on WordPress 7.1, PHP 8.3 and Divi 5.13.1. Other provider versions/editors and process-death recovery are outside this qualification.

= 1.5.42 =

* Adds Rank Math 1.0.279 page SEO title and meta description read, set and clear, with plain-text validation, preview, fresh-checksum writes and typed recovery.
* Preserves exact absent, empty and template originals during restore; existing canonical/noindex recovery records retain later text changes. Refresh checksums after upgrading.
* Native Classic editor save/reopen, frontend output, clear/default fallback, exact recovery and permission/default-drift guards passed on WordPress 7.1, PHP 8.3 and Divi 5.13.1. Other provider versions and block-editor behavior are outside this qualification.

= 1.5.41 =

* Adds The SEO Framework 5.1.4 canonical URL set/clear and noindex set/reset-to-default for pages, with previews, fresh indexing checksums and typed operation recovery. Other robots directives retain their inheritance.
* Preserves absent numeric provider defaults during writes and refreshes the provider sitemap after updates and restores. TSF retains custom canonical URLs under noindex while suppressing generated canonical output.
* Native Classic editor save/reopen, exact empty/zero/force-index recovery, frontend output, sitemap restoration, homepage precedence and permission/default-drift guards were verified on WordPress 7.1, PHP 8.3 and Divi 5.13.1. Other TSF versions and block-editor behavior are outside this qualification. Existing title/description operations remain unchanged.

= 1.5.40 =

* Adds Rank Math 1.0.279 canonical URL and noindex tools for pages, with previews, fresh-checksum writes and typed recovery snapshots. Preserves other robots directives and refreshes the provider sitemap after updates and restores.
* Requires completed Rank Math setup and page/metadata permissions. Update Free Agent and MCP together, then restart the MCP server. Rank Math suppresses canonical output on noindex pages; external caches may require separate refresh.
* Native Classic editor save/reopen, frontend output, primed sitemap exclusion/restoration and recovery were verified on WordPress 7.1, PHP 8.3 and Divi 5.13.1. Block editor and other Rank Math versions are outside this qualification. The SEO Framework continues to support title/description only.

= 1.5.39 =

* Adds named site-wide Custom CSS blocks with previews, fresh-checksum writes and seven-day recovery snapshots. Preserves unrelated CSS and theme options; restores use the dedicated CSS tool.
* Initialize or reconcile through Divi > Theme Options > General > Custom CSS, save visibly, then read again. Missing or divergent storage is refused; no automatic repair. CSS support is bounded and scoped to the active theme.
* Pair with MCP 1.5.68 and restart the server. Native editing, frontend rendering, recovery and child-theme isolation were verified on WordPress 7.1, PHP 8.3 and Divi 5.13.1.

= 1.5.38 =

* Variable scans now report incompatible legacy non-color IDs, whether they are defined, and their known page/preset references. Scan coverage and truncation are explicit. Existing orphan and unused classifications are unchanged. Native page-usage detection is not proof of successful frontend rendering.
* Existing mixed-case or underscore IDs still need reviewed replacement variables and reference updates. No variable is renamed or deleted automatically; zero known references does not establish that deletion is safe.
* Pair with MCP 1.5.65.

= 1.5.37 =

* Read and update page-wide Content Area and Section backgrounds on ordinary Divi pages. Supports previews, literal colors, transparency and clearing to native defaults, with checksum checks and preservation of unrelated page data. Explicit per-section backgrounds remain intact.
* Pair with MCP 1.5.64. Native checks covered WordPress 7.1, PHP 8.3 and Divi 5.13.1; public builder remains 1.4.11.

= 1.5.36 =

* Supports registered third-party Divi modules in module read/update/move, Theme Builder block insertion and runtime schema discovery. Namespaced extension identifiers are preserved; unrelated WordPress blocks remain refused and the native schema dump remains native-only.
* Use MCP 1.5.63 with Free Agent 1.5.36 for the complete correction. Native checks covered FluentCart Store Logo, not every extension or version. Public builder remains 1.4.11.

= 1.5.35 =

* Identifies the first failing post or metadata row when exact-set preset deletion cannot establish complete reference evidence. Diagnostics include valid record IDs and a bounded failure reason without exposing stored content. Preview and apply keep the same deletion safeguards; no content is repaired automatically.

= 1.5.34 =

* Links empty header/footer inputs to the active enabled default template’s existing layouts when creating a Theme Builder template, preserving region enabled states. Preview and apply report resolved sources. Missing defaults use explicit native-theme fallback; invalid inheritance is refused before changes. Existing templates are not automatically repaired.

= 1.5.33 =

* Initializes Builder enablement and page-compatibility metadata on newly saved Divi Library items. Existing library items are not automatically repaired; content, layout type and scope behavior are unchanged.

= 1.5.32 =

* Rejects plain strings at button.innerContent.desktop.value across Divi modules, including Contact Form and Login, with the existing button_innercontent_string error. Valid text objects and standalone Button styling checks are unchanged.

= 1.5.31 =

* Preserves header, body and footer layouts referenced by other templates when trashing or permanently deleting a Theme Builder template. Preview and apply report retained layouts; failed reference checks stop before changes. Unshared layout cleanup is unchanged.

= 1.5.30 =

* Adds native group-preset composition to module preset create/update and exposes stored links in inspection. Omitted links are preserved; an explicit empty map clears them. Use MCP 1.5.58 and reconnect to refresh capabilities.
* Clarifies heading warnings: choose explicit levels according to document hierarchy. Typography and warning detection are unchanged.

= 1.5.29 =

* Generates lowercase IDs for new non-color design variables compatible with Divi's detector; refuses invalid supplied IDs instead of silently renaming them.
* Leaves existing variable IDs and references untouched. Existing permissions and compatibility requirements are unchanged.

= 1.5.28 =

* Repairs explicit-index updates of canonical empty native Text modules; empty update requests remain no-ops.
* Marks Inspector consumer coverage unavailable when reads fail or omit requested posts. Partial results do not imply a complete scan or safe deletion.
* Existing capabilities and compatibility requirements are unchanged.

= 1.5.27 =

* Adds real preset-deletion previews and guarded exact-ID set deletion with a required registry checksum and fresh bounded reference checks. Legacy single-ID deletion retains its default-only guard; exact-set checks cannot be bypassed with force.
* Preserves literal pseudo-escapes inside native Code content strings while sharing serialization checks between validation and writes. JSON and block delimiters must remain valid.
* Preserves valid empty page content in uncached reads instead of treating it as unavailable, including guarded write readback.

= 1.5.26 =

* Adds optional bounded page-content reads with UTF-8-safe chunks and a full-content checksum required for continuation. Content drift refuses continuation rather than mixing versions.
* Updated MCP servers check the precise bounded-read capability before fetching a page from an older plugin. Default reads, authentication, permissions, writes and compatibility requirements are unchanged.
* Bounds returned chunks, not upstream memory use: each request still reads and hashes the full content. This is not a snapshot service or a guarantee for every client.

= 1.5.25 =

* Adds a read-only Design System dashboard for existing presets, variables and sampled consumers, with explicit partial coverage and unresolved references.
* Exposes direct variable-reference IDs in preset inspection. Zero references do not mean safe to delete; stored settings are not computed styles.
* Accounts for supported preset-provided container layout settings in validation warnings, preserving inline precedence and unresolved-reference warnings. Write behavior and compatibility requirements are unchanged.

= 1.5.24 =

* Corrects the Setup Guide book icon's vertical alignment in the DiviOps dashboard on WordPress 7.1.
* Presentation only; existing behavior and compatibility requirements remain unchanged.

= 1.5.23 =

* Adds basic Free updates for one existing SCF 6.9.4 top-level text field, with preview by default, expected-state checks and persisted readback.
* No atomic CAS, SCF snapshot rollback or full native-form equivalence; existing Divi bindings/design are not authored.

= 1.5.22 =

* Shows unloaded optional add-ons as Not active and places read-only snapshot history after the component overview, collapsed by default with its count visible.
* Adds internal protected-restore support: capture the current layout before restoration, verify the recovery point against the actual after-state, and allow at most one bounded recovery attempt on failure.
* Keeps basic snapshot inspection and guarded restore Free. Direct Free restore behavior is unchanged; this adds no public tool, restore UI or full-site backup.

= 1.5.21 =

* Refreshes the scoped native WordPress admin dashboard with a clearer installed-component overview and expandable read-only snapshot metadata.
* Preserves existing access and compatibility requirements. Displayed status does not verify MCP connectivity; snapshots are not full-site backups.

= 1.5.20 =

* Supports standard WordPress Posts alongside Pages through the existing status endpoint.
* Preserves mapped edit and applicable publish permission checks before dry-run plans and no-op responses. Custom post types and attachments remain unsupported; scheduling is not expanded.

= 1.5.19 =

* Fixes native module updates that were refused when WordPress canonically escaped HTML inside unchanged module attributes.
* Uses the existing canonical serializer for the selected module while preserving strict content integrity, backups and rollback behavior.

= 1.5.18 =

* Adds bounded source/target evidence and prerequisite checks for an existing native staff-detail Theme Builder body through the cross_env_staff_body_evidence capability.
* Keeps inspection and preflight Free; applying the reviewed body design requires Pro staff-body support. Target records, field definitions and template assignments are not created or changed.
* Bridges changed Pro body writes to the existing Free recovery store; dry-run and already-converged requests create no snapshots. This is not general body migration or arbitrary custom-field mapping.

= 1.5.17 =

* Adds optional body layout content to the existing Theme Builder template-creation operation, including the new body's ID and template link.
* Checks body create/publish permissions and combined layout-content limits before dry-run planning or writes, using the existing core sanitization path.
* Advertises body support through the precise tb_template_create_body capability. Updated MCP clients refuse nonempty body requests against older plugins; omitted or empty body content preserves existing behavior.
* Creates the requested layout without a global Theme Builder save or unrelated legacy-template cleanup.

= 1.5.16 =

* Adds an optional exact-checksum guard to full-content page updates, including a fresh pre-write read that refuses concurrent page drift before mutation.
* Advertises exact-checksum enforcement separately from the legacy unconditional writer so clients can gate checksum-dependent workflows through the capability handshake.
* Enables receipt-owned Pro workflows to bind reviewed page content to the guarded Free write path while preserving legacy behavior when the optional checksum is omitted.

= 1.5.15 =

* Restores the advertised PHP 7.4+ compatibility by moving constants out of traits, preventing fatal activation errors on PHP 7.4 through 8.1.
* Preserves the existing Divi Post Filter compatibility repair and authoring input limits without changing their behavior.

= 1.5.14 =

* Adds cumulative input, block, nesting and string limits before full-content dry-run plans or writes, including combined Theme Builder layouts.
* Keeps native-first authoring with intentional custom HTML and preserves existing permissions, sanitization and operation-specific backup/readback safeguards.

= 1.5.13 =

* Confirms compatibility with WordPress 7.1 and updates the WordPress.org compatibility metadata.
* Keeps the MCP server, capabilities, REST behavior, and Free/Pro boundary unchanged from 1.5.12.

= 1.5.12 =

* Repairs the exact affected Divi 5.10/5.11 Post Filter product-price permission callback while preserving its route-specific nonce and editor authority boundary.
* Preserves exact upload-path provenance for reviewed cross-environment media matching, including custom upload locations and root-level files.
* Rejects ignored legacy Link-module attribute paths and fails closed when the canonical SEO provider plugin directory is unavailable.

= 1.5.11 =

* Adds stronger handshake and target-identity evidence for connected MCP health diagnostics while preserving the existing direct MCP and WordPress REST workflows.
* Enforces request-aware create and publish permissions before page status plans or mutations, including fixed-publish Canvas, Divi Library, and Theme Builder creation paths.
* Hardens access to Divi-owned global variable and preset registries without changing their storage keys or behavior.

= 1.5.10 =

* Adds provider discovery plus guarded get, set, and clear operations for explicit The SEO Framework title and description metadata on one editable post.
* Adds dry-run, checksum drift refusal, exact no-op, provider readback, lifecycle/cache evidence, and request-local rollback verification for supported metadata changes.
* Keeps the SEO surface semantic and explicit-metadata-only: generic postmeta and automatic Divi, dynamic-content, or Theme Builder description extraction are not included.

= 1.5.9 =

* Extends read-only cross-environment source and target evidence to existing Theme Builder headers and footers when the connected capability supports footer evidence.
* Adds metadata-only local storage sequence evidence so Pro retention workflows can order same-second rollback snapshots safely without exposing stored payloads.
* Keeps basic one-site snapshot capture, list, get, delete, dashboard inspection, and guarded restore in Free.

= 1.5.8 =

* Adds a guarded preset-registry doctor for diagnosing and repairing duplicate or stale preset registry entries.
* Improves nested module moves with a parser-backed fallback when direct block parsing cannot preserve the requested placement.
* Rejects foreign CSS variable references recursively across supported Divi content and design writers.

= 1.5.7 =

* Adds guarded rollback snapshots for Divi content writes, including snapshot list/get/delete surfaces and restore support with checksum drift checks.
* Adds dashboard-ready rollback snapshot inspection data for operator review before restore.
* Keeps restore operations protected by readback verification and cache invalidation evidence.

= 1.5.6 =

* Adds typed WordPress menu tools for creating menus, adding page/custom-link items, reading normalized menu trees, and assigning registered theme locations through the DiviOps capability handshake.
* Adds safer FluentCart 1.5 Advanced Variations read support for attribute metadata inspection while continuing to refuse unsupported write shapes.
* Adds read-only post taxonomy term inspection through the sanctioned WP-CLI fallback path.

= 1.5.5 =

* Adds richer DiviOps preflight metadata for the MCP server, including plugin version records used by `diviops_meta_info`.
* Keeps authenticated DiviOps REST endpoints and capability handshake support aligned with the current MCP server release.
* Keeps `Stable tag` aligned with the plugin header version.

== Upgrade Notice ==

= 1.5.66 =

Use Free Agent 1.5.66 and MCP Server 1.5.90 together for wording previews and ordinary library undo. Update the server command as shown in the changelog and restart your client.

= 1.5.65 =

Important fix: on pages with global modules, choosing a module by its position could change a different module on the same page. Update before making further edits like this. If something changed unexpectedly, compare the page with an earlier revision. Confirmed in 1.5.64. May affect older versions.

= 1.5.64 =

Update MCP Server to 1.5.89 to preview and confirm plain text edits without Divi. Published page edits go live immediately.

= 1.5.63 =

Update the MCP server to 1.5.88 to create drafts with layouts and Media Library images without Divi.

= 1.5.62 =

Update the MCP server to 1.5.87 for the WordPress draft preview. Creating new Divi presets requires 64-bit PHP.

= 1.5.61 =

Update to save new presets in a format Divi’s MCP accepts. Older presets are unchanged. See the changelog if a module type still refuses preset edits.

= 1.5.60 =

SCF 6.9.11 support is here. The site owner must first [allow the field](https://github.com/oaris-dev/diviops/blob/main/SETUP.md#scf-field-permissions) for the whole post type. Use only for non-sensitive fields.

= 1.5.59 =

See what Pro offers and find pricing from the DiviOps dashboard. Building and editing native Divi pages stays Free.

= 1.5.58 =

Update for WordPress Plugin Check compatibility in background reference checks and Divi cache cleanup.

= 1.5.57 =

Update for preset-aware Button warnings and guidance on misplaced layer labels.

= 1.5.56 =

Update to protect colors and variables used by Divi 5.20 modes and keep the default mode in sync when editing a base value.

= 1.5.55 =

Update for post-specific Divi cache cleanup and protection for global colors used in page backgrounds.

= 1.5.54 =

Install on the source site before exporting layouts with CSS or Code. Pair with Agent Pro 1.0.21-beta on the destination for rendering-page cache invalidation.

= 1.5.53 =

Pair with DiviOps MCP Server 1.5.81 to check FluentCart activation on Free sites. The server can distinguish confirmed inactivity from missing information when connecting to an older Agent.

= 1.5.52 =

Pair with DiviOps MCP Server 1.5.78 to guard canvas content replacements. Supply the reviewed checksum on preview and apply to detect intervening edits. Concurrent edits after comparison can still race.

= 1.5.51 =

Inspect the saved shell and ordered children of a Divi component Slot. In Divi 5.19.1, Builder Ask can use the read-only preview after first-use trust approval. For MCP clients, pair with DiviOps MCP Server 1.5.77.

= 1.5.50 =

Adds optional reviewed-content checksum guards for module and Theme Builder layout updates. Pair with MCP 1.5.76. Stale content is refused before backup or mutation. This is optimistic comparison, not an atomic lock; existing safeguards remain unchanged.

= 1.5.49 =

Corrects no-op and recovery-outcome reporting. Already-present module attributes avoid another write; recovery is reported as restored only after verification. Existing permissions, validation and compatibility gates are unchanged.

= 1.5.48 =

Adds dashboard First steps guidance. MCP and authoring skills still require separate client setup; existing permissions and compatibility gates are unchanged.

= 1.5.47 =

Pair with MCP 1.5.74 and reconnect for the new Rank Math stored-value inspector. Inspection does not establish effective SEO, write readiness or retry safety. Existing semantic version gates remain intact.

= 1.5.46 =

Updates the optional companion's dashboard label to DiviOps Visuals. No companion installation, content migration or MCP reconnect is required for this label change.

= 1.5.45 =

Improves exact-version support diagnostics and scoped verification evidence. No new provider versions, automatic downgrade or override. Reconnect MCP after supported updates.

= 1.5.44 =

Fixes cleanup previews on sites with optional SQL NULL metadata. No metadata normalization or automatic preset deletion. Existing deletion safeguards remain required.

= 1.5.43 =
Adds Free text recovery and operation-outcome evidence for supported SEO providers. Pair with MCP 1.5.72 for the new transport parameters; Pro rollout additionally requires compatible Pro capabilities. Existing indexing behavior and global compatibility floors are unchanged.

= 1.5.42 =

Adds Rank Math title/description tools. Pair with MCP 1.5.71 and restart the server. Refresh checksums; existing recovery records remain supported.

= 1.5.41 =

Adds TSF 5.1.4 canonical/noindex page tools. Pair with MCP 1.5.70 and restart the server. Use indexing.checksum for indexing updates and restores.

= 1.5.40 =

Adds Rank Math canonical/noindex page tools. Pair with MCP 1.5.69 and restart the server. Complete Rank Math setup before use.

= 1.5.39 =

Adds named Custom CSS blocks with preview and recovery. Pair with MCP 1.5.68. Initialize through Divi Theme Options, then read fresh state before applying.

= 1.5.38 =

Adds legacy variable diagnostics without automatic migration. Pair with MCP 1.5.65.

= 1.5.37 =

Adds page-wide Divi background settings. Update the MCP server to 1.5.64 for the matching tools.

= 1.5.36 =

Adds registered Divi extension targeting, insertion and schema discovery. Update the MCP server to 1.5.63 for the complete correction.

= 1.5.35 =

Locates incomplete evidence that blocks exact-set preset deletion. No MCP update or compatibility change is required.

= 1.5.34 =

Corrects default header/footer inheritance for newly created templates. Use MCP 1.5.62 for matching guidance. Existing templates are not automatically repaired.

= 1.5.33 =

Adds the missing Builder metadata when saving new library items. Existing items are not automatically repaired. No MCP update or compatibility change is required.

= 1.5.32 =

Catches malformed button text in composite Divi modules before rendering, including Login without an authenticated preview. No MCP update or compatibility change is required.

= 1.5.31 =

Protects shared Theme Builder layouts during template trash and permanent deletion. Update MCP to 1.5.61 for matching guidance. Preview and apply report retained layouts; unshared cleanup is unchanged.

= 1.5.30 =

Adds native module preset composition; update MCP to 1.5.58 and reconnect. Omitted links are preserved; an explicit empty map clears them. Heading guidance follows document hierarchy without changing typography.

= 1.5.29 =

Generates lowercase IDs for new non-color design variables and refuses invalid supplied IDs. Existing IDs and references are not repaired or renamed. Permissions and compatibility requirements are unchanged.

= 1.5.28 =

Fixes explicit-index edits of canonical empty native Text modules and reports incomplete Inspector consumer reads as unavailable. Partial results are not complete coverage or deletion approval. Existing capabilities and compatibility requirements are unchanged.

= 1.5.27 =

Adds guarded exact-ID preset deletion and real previews, preserves literal native Code text, and fixes empty-content readback. Use MCP 1.5.55 and reconnect to refresh capabilities. Exact-set deletion requires a reviewed checksum; legacy single-ID deletion has no reference checks.

= 1.5.26 =

Adds optional checksum-bound page-content chunks with MCP 1.5.54. Restart the MCP session after updating to refresh capabilities. Default reads and permissions are unchanged; this is not a saved snapshot.

= 1.5.25 =

Adds read-only design-system inspection and preset-aware layout warnings. Usage coverage is partial, not deletion approval or computed styles. Existing write behavior and compatibility requirements remain unchanged.

= 1.5.24 =

Corrects the Setup Guide icon alignment on WordPress 7.1. Existing behavior and compatibility requirements remain unchanged; no MCP or Pro update is required for this Free dashboard fix.

= 1.5.23 =

Adds the basic Free SCF text-value writer for MCP 1.5.52. Requires SCF 6.9.4 and an existing applicable text field. Preview first; restart MCP to refresh capabilities. Expected-state/readback checks are not atomic CAS, rollback or full native-form save.

= 1.5.22 =

Clarifies add-on status and collapses snapshot history by default. Supplies the Free-owned protection service for reviewed recovery workflows. Basic Free restore remains available with its existing behavior; no global MCP or Pro version floor is raised.

= 1.5.21 =

Refreshes the native WordPress admin dashboard with a clearer installed-component overview and expandable read-only snapshot metadata. Existing access and compatibility requirements remain. Status does not verify MCP connectivity; snapshots are not full-site backups.

= 1.5.20 =

Fixes status updates for standard Posts alongside Pages. Existing edit/publish permissions, dry-run and no-op checks remain. Custom post types and attachments are unsupported. Scheduling is unchanged; no new MCP or Pro version floor is introduced.

= 1.5.19 =

Fixes false content-integrity refusals when editing native modules containing HTML attributes. Existing permissions, backups and rollback checks remain. MCP and Pro versions do not need to change for this fix.

= 1.5.18 =

Adds bounded staff-body evidence and recovery support. Apply requires a body-aware MCP client and Pro staff-body capability. Restart MCP after updates to refresh the capability handshake. Unrelated tools retain their compatibility gates.

= 1.5.17 =

For guided shared-detail workflows needing a new Theme Builder body layout. Use an updated MCP client and restart its session to refresh the capability handshake before requesting body content. This is not a general Visual Builder save guarantee.

= 1.5.16 =

Recommended for receipt-owned Pro page workflows that require exact page-checksum drift protection. MCP server and WordPress plugin versions remain independent; capability advertisement is the compatibility gate.

= 1.5.15 =

Required for sites running PHP 7.4 through 8.1. Update normally from WordPress, or manually replace the plugin with the 1.5.15 ZIP if the prior version triggered Recovery Mode.

= 1.5.14 =

Adds cumulative authoring input limits while keeping native-first guidance and the existing capability gate.

= 1.5.13 =

Confirms compatibility with WordPress 7.1. MCP server and WordPress plugin versions remain independent; capability advertisement is the compatibility gate.

= 1.5.12 =

Recommended for Divi 5.10/5.11 sites and reviewed cross-environment media workflows. MCP server and WordPress plugin versions remain independent; capability advertisement is the compatibility gate.

= 1.5.11 =

Recommended for beta users who want stronger target evidence and request-aware create/publish permission enforcement.
