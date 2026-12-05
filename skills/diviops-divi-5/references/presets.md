# Divi 5 Preset System

## Table of Contents

- [Architecture](#architecture) — layers, variable tokens, preset types, storage format
- [How Presets Are Referenced](#how-presets-are-referenced-in-block-markup) — attribute-level, stacking, Composable Settings, module-level, cascade
- [oa Design System — Tokens](#oa-design-system--design-tokens) — naming, colors (35), font sizes (15), line heights (3), spacings (13), radii (6)
- [oa Design System — Presets](#oa-design-system--attribute-level-presets) — headings, body, color overrides, buttons, module-level
- [MCP Generation Examples](#mcp-generation-examples) — preset in blocks, color opacity
- [MCP Endpoints](#mcp-endpoints-for-presets) — audit, cleanup, update, delete
- [When to Use Presets vs Inline](#when-to-use-presets-vs-inline-styles)
- [Optional Role Ownership: Cybersecurity CTA](#optional-role-ownership-cybersecurity-cta)
- [Manifest Schema](#design-system-manifest-schema) — `.claude/design-system.json` structure

## Architecture

Divi 5 has two preset levels that work together with design token variables:

```
Layer 1: Variables ($variable()$ tokens)     ← atomic values (colors, sizes, spacing)
    ↓ referenced by
Layer 2: Attribute-Level Presets             ← shared style fragments (fonts, buttons)
    ↓ composed into / referenced by
Layer 3: Module-Level Presets               ← full component styles
    ↓ referenced in
Block Markup (groupPreset / modulePreset)   ← page generation
```

### Variable Tokens

Variables are stored in the Divi Variable Manager. 7 native types (Divi 5.7.4 added `gradients`):

| Type | ID prefix | Storage | Example |
|------|-----------|---------|---------|
| `colors` | `gcid-` | `et_divi.et_global_data.global_colors` | `gcid-oa-primary-500` → `#3a7a6a` |
| `numbers` | `gvid-` | `et_divi_global_variables.numbers` | `gvid-oa-size-h1` → `clamp(30px, 8vw, 100px)` |
| `fonts` | `--et_global_` | `et_divi_global_variables.fonts` | `--et_global_heading_font` → `Open Sans` |
| `strings` | `gvid-` | `et_divi_global_variables.strings` | Arbitrary text |
| `images` | `gvid-` | `et_divi_global_variables.images` | Base64 or URL |
| `links` | `gvid-` | `et_divi_global_variables.links` | URL values |
| `gradients` *(5.7.4)* | `gvid-` | `et_divi_global_variables.gradients` | structured `$variable({type:gradient,…settings…})$` token — see caveat below |

On Divi 5.20.0, the dynamic-content color popup and non-color pickers such as numeric padding may list ungrouped variables alphabetically. For a stable picker order, arrange the variables in an explicit group. The module color palette, dynamic-content popup and numeric picker all followed the group’s member order in both Day and Night.

> **Gradient-variable value shape (5.7.4, VB-verified 2026-06-15):** a renderable `gradients` entry's stored `value` is itself a `$variable({"type":"gradient","value":{"name":"gradient","settings":{"enabled":"on","stops":[{position,color},…],"type":"linear|circular|elliptical|conic","direction","directionRadial","length","overlaysImage"}}})$` token — **not** a raw CSS `linear-gradient(…)` string. Divi defines the `--gvid-…` custom property only for the structured shape; a CSS-string value is referenced (`var(--gvid-…)`) but never defined, so any bound module renders nothing. Create gradient variables either in the VB Variable Manager **or** via `diviops_variable_create({type:"gradients", gradient:{stops:[…], type, direction, …}})` (diviops-agent ≥ 1.5.4 / server ≥ 1.5.28) — the server serializes this exact token. A raw CSS-string `value` is rejected.

**Token format in block attrs** — note the `$` on BOTH ends:
```json
"$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-size-h1\",\"settings\":{}}})$"
```
- Colors use `"type":"color"`, gradient variables use `"type":"gradient"`, everything else uses `"type":"content"`
- **The trailing `$` is required** — without it, the token silently fails to resolve
- Resolved at render time: colors → HSL transform, numbers/fonts → `var(--name)`

**Storage byte forms (Divi 5.3.x).** Inside block-attrs JSON the inner quotes of `$variable({...})$` payloads can be stored as `\"` (2-byte VB-canonical) or `"` (6-byte JSON unicode escape). Both decode identically through Divi's outer block-attrs parse. Three pathological forms can leak in via callers and silently break renders or block parsing:
- `\\u0022` (7 bytes) — extra backslash; produced when a caller passes the 6-byte form through an extra JSON encoding layer (over-escape, render-only failure on certain attr paths like `module.decoration.background.color`, `spacing.margin`, `border.styles.color`, `layout.columnGap` — leaks literal `0022` into CSS)
- `\u005cu0022` (11 bytes) — backslash itself unicode-encoded (over-escape, same render-only failure mode); the form observed in the wild on Divi 5.3.x mass-corruption events
- bare `"` (1 byte) — under-escape; produced when an agent transcribes `section_get` markup (which emits inner quotes as `&quot;` HTML entities) and a layer in the agent → MCP → WP pipeline strips one level of escaping. The bare quote prematurely terminates the OUTER block-attrs string at parse time — the WP block parser silently drops ALL attrs from the affected module. Section appears to save (`success: true`) but renders empty / broken.

**MCP write tools normalize all three pathological forms inside `$variable(...)$` token regions** (`diviops-server/src/wp-client.ts`) — a `diviops_section_get → diviops_section_replace` round-trip on legacy broken bytes self-heals. Bytes outside token regions are preserved (so a string-variable value or a code sample documenting the broken form round-trips unchanged). The normalizer runs in two passes: first collapses over-escaped forms to canonical `\"`, then escapes any remaining bare `"` (a negative lookbehind skips already-canonical `\"` so the second pass is idempotent). For non-MCP-touched content (e.g., direct DB writes or custom PHP that bypasses the MCP), recover with a two-target `str_replace` that handles both pathological over-escape forms:

```php
$new = str_replace(
  ['\u005cu0022', '\\\\u0022'],   // 11-byte and 7-byte broken forms
  '\"',                          // canonical 2-byte
  $post->post_content
);
$wpdb->update($wpdb->posts,
  ['post_content' => $new],
  ['ID' => $id], ['%s'], ['%d']);
clean_post_cache($id);
```

**`wp_update_post` hazard (custom PHP / eval-files / non-MCP REST endpoints).** WP's `wp_insert_post` / `wp_update_post` runs `wp_unslash()` on `post_content`, stripping one level of backslashes from ALL `\uXXXX` escapes — not just variable-token quotes: `"` (variable expression `"`), `<` / `>` (HTML `<` / `>` in `content.innerContent`), `&` (HTML `&`), `/` (`/`). All become `u0022` / `u003c` / etc. (no leading backslash) — variable expressions silently fail to resolve and HTML tags render as literal text (e.g. `<p>` becomes the visible string `u003cpu003e`). Damage is irreversible without a pre-`wp_update_post` revision. **When writing variable-token-bearing markup from PHP, bypass `wp_update_post` — write directly via `$wpdb->update($wpdb->posts, ['post_content' => $new], ['ID' => $id], ['%s'], ['%d'])` followed by `clean_post_cache($id)`.** The diviops-agent plugin uses `wp_slash()` to compensate at REST endpoints; that path is safe. Recovery regex for stripped-backslash damage (run on storage): `preg_replace('/(?<!\\\\)u0022/', '\\u0022', $content)` — the negative lookbehind avoids double-prefixing already-correct tokens.

**VB round-trip compatibility (Divi 5.10.1, verified 2026-08-13).** A no-semantic-change Visual Builder save preserved full color-variable payloads on the tested `divi/heading` background, border, and spacing paths without introducing doubled quote escapes. Reopening VB and loading the frontend retained the resolved background/border styling with no literal token or `0022` leak. This closes only those exact Heading paths; other modules and path variants remain unverified because the historical corruption was path-specific. Keep the MCP token normalizer unchanged as an input-safety guard and recovery path for malformed caller input or older content.

### Preset Types

**Module-level presets** (`type: "module"`) — stored under `module.*` in `et_divi_builder_global_presets_d5`. Apply to a specific module type. Referenced in block markup via `modulePreset`.

**Attribute-level presets** (`type: "group"`) — stored under `group.*`. Apply to a specific attribute group (font, button, border, etc.). **Shareable across module types.** Referenced in block markup via `groupPreset`.

### HTML ID Ownership (Divi 5.13)

**Source-verified, with bounded Heading runtime verification below:** Divi 5.13 `Module::render()` no longer suppresses preset-sourced custom-attribute rows named `id`. The inspected 5.12.1 source did suppress them; that historical finding remains valid. Repeated modules inheriting the same preset-provided HTML ID can therefore emit duplicate IDs in 5.13, with no per-instance uniqueness repair in this render path.

- Use **classes**, not static HTML IDs, in reusable module/group presets. When an instance needs an ID, author a unique module-local custom-attribute row in `module.decoration.attributes.desktop.value.attributes` with `name: "id"` and `targetElement: "main"`.
- A local custom-attribute row overrides a preset row with the same `name` and `targetElement` through `ArrayUtility::apply_mergeable_fields_logic()`. This is attribute-row precedence, not a blanket guarantee that every local-ID input wins.
- The separate CSS-ID field (`module.advanced.htmlAttributes`) is applied earlier. A resolved preset custom-attribute `id` is merged later and can replace that wrapper ID through `AttributeUtils::merge_attribute_values()`. Do not rely on the separate CSS-ID field to override an inherited custom ID.

**Bounded runtime verification (2026-09-14):** On Divi 5.13 / WordPress 7.1 / PHP 8.4.18, the same two Heading modules sharing one nondefault module preset were tested in three states: inherited custom IDs rendered duplicates; unique module-local custom-ID rows rendered distinct IDs; separate CSS-ID fields did not override the inherited custom ID. One completed native VB Save per state preserved WordPress-parsed module attributes and the expected HTTP-rendered IDs before/after. This verifies Divi behavior only: the test used older DiviOps Free 1.5.13 / Pro 1.0.8-beta. Other modules, group-preset configurations, current DiviOps package compatibility, and full Divi 5.13 adoption are not qualified by this test.

### Map Height Defaults (Divi 5.13, source-verified)

Map and Fullwidth Map move the `440px` module-height fallback from default render attributes to default printed-style attributes. Keep intentional preset/local heights at `module.decoration.sizing.desktop.value.height`; do not seed `440px` into every module instance to reproduce the fallback, as that creates an explicit local override. This is default/preset ownership, not a new authoring path or a native VB/runtime verification claim.

### Storage Format

```
et_divi_builder_global_presets_d5 (option)
├── module
│   └── {moduleName}
│       ├── default: "preset-id"
│       └── items
│           └── {preset-id}
│               ├── type: "module"
│               ├── attrs / styleAttrs / renderAttrs
│               └── groupPresets: { ... }     ← references to attribute-level presets
└── group
    └── {groupName}                           ← e.g. "divi/font", "divi/font-body", "divi/spacing"
        ├── default: "preset-id"
        └── items
            └── {preset-id}
                ├── type: "group"
                ├── groupName: "divi/font"
                ├── groupId: "designTitleText"
                ├── primaryAttrName: "title"
                ├── attrs / styleAttrs / renderAttrs
```

**Attribute-level preset fields:**
- `groupName` — the VB component: `divi/font`, `divi/font-body`, `divi/button`, `divi/spacing`, etc.
- `groupId` — the slot identity. Pre-5.4.0 was always a short identifier (`designTitleText`, `designText`, `button`); from 5.4.0 onward, **Composable Settings group presets use the dotted attribute path** as `groupId` (e.g. `title.decoration.spacing`, `module.decoration.spacing`, `content.decoration.spacing`)
- `moduleName` — the module the preset was created on (informational, not a restriction)
- `attrs` — present whenever the preset has any styling
- `styleAttrs` — present when `attrs` has CSS-emitting fields. Strips structural-only fields (e.g. `headingLevel`)
- `renderAttrs` — present only when the preset carries attrs that need a per-instance render merge (Pass B). Most VB-saved presets do NOT have this key. Pure chain-ref-only group presets have neither `styleAttrs` nor `renderAttrs` — just a single `attrs` bucket containing `groupPreset.<slot>.presetId` chain refs

**Three observed VB-saved bucket shapes** *(VB-verified 2026-05-04)*:
- **`{attrs}` only** — pure chain-ref group presets with no own styling
- **`{attrs, styleAttrs}`** — most spacing/typography presets observed in this project
- **`{attrs, styleAttrs, renderAttrs}`** — observed on Text presets that carry `module.advanced.text.text.orientation` (one confirmed Pass-B-feeding case)

> The full trigger matrix for renderAttrs population is **not yet characterized**. We've confirmed `module.advanced.text.text.orientation` triggers it; other attrs likely do too (transform, sticky, dimensional overrides per the Pass B documentation below) but those have not been VB-observed in this project. Treat "missing renderAttrs" as the default and presence as the special case until the matrix is fully mapped.

MCP `diviops_preset_create` writes all three buckets uniformly (full-mirror — see "Full-mirror mitigation" below). This is intentional for Pass-B-consumer consistency, but the bucket-shape divergence from VB is a real difference. Diff/audit tools comparing VB-authored vs MCP-authored presets must not treat missing `renderAttrs` as drift — it's a structural choice on VB's side.

### CSS Emission (Dual-Pass)

Divi renders a preset-affected module's CSS via **two parallel passes** on every render:

| Pass | Selector | Source | Specificity |
|------|----------|--------|-------------|
| **A** | `.preset--module--{module}--{uuid}` | `preset.attrs` | low (single class) |
| **B** | `body #page-container .et_pb_section .et_pb_{module}_N` | `preset.renderAttrs` (merged into instance attrs) | high (parent chain) |

When both passes emit the same declaration, **Pass B wins** due to higher specificity.

#### When does Pass B emit?

Pass B emission is **conditional**, not universal. The full trigger matrix (module type × property type × value type × responsive keys) is not yet characterized — treat it as "verify, don't assume."

**Confirmed emission cases:**
- `divi/row` with responsive dimensional overrides in `renderAttrs` (e.g. phone-breakpoint gutter `calc()`) — concrete case from the stale-`renderAttrs` bug that motivated the full-mirror fix.
- `divi/button` with literal dimensional values (width, height) — reference case from upstream Divi investigation.

**Confirmed non-emission cases:**
- Module presets with CSS-variable values (`var(--space-*)`, `$variable()$` tokens) on layout / flex / padding properties. Observed across 6 adopted presets in a live project: Pass A alone carried, no Pass B rule rendered, no specificity conflict.

#### Full-mirror mitigation (already shipped)

`diviops_preset_create` and `diviops_preset_update` write `attrs = styleAttrs = renderAttrs` on every call. This keeps the two passes in lockstep: the "values disagree" branch that causes stale-Pass-B bugs is eliminated regardless of whether Pass B actually emits for a given combination. **Tools authored against the MCP surface don't need to predict Pass B emission to be correct.**

> **VB-divergence note** — VB writes a 1/2/3-bucket shape based on whether the preset carries Pass-B-emitting attrs (see "Three observed VB-saved bucket shapes" above). MCP's full-mirror is intentionally more conservative for Pass-B-consumer correctness, but means MCP-authored and VB-authored presets are not byte-equivalent on the registry side. Whether VB round-trips an MCP-authored preset cleanly (saves it back without rewriting the bucket shape) is **not yet verified** — see the "MCP-authoring of new shapes" caveat in the MCP Endpoints section.

The scenario where prediction still matters: **external** consumers relying on Pass B for CSS-specificity guarantees (e.g. "this preset should beat a theme stylesheet rule").

#### Guidance for downstream authors

- If you need Pass B specificity to beat a competing rule, **verify emission empirically** before shipping. Save the preset, render a real page that references it, then inspect the generated Divi stylesheet — either the on-disk static-cache file at `wp-content/et-cache/{post_id}/et-*.css` or the linked CSS payload via browser DevTools — and grep for a rule scoped to `.et_pb_{module}_N`. Note: `diviops_render_preview` only returns the rendered HTML; it does not exercise the static-cache CSS pipeline where Pass B rules are emitted, so it can't confirm emission.
- Don't generalize from the `divi/button` reference case — other module types emit Pass B unpredictably.
- Report new emission / non-emission cases upstream so the trigger matrix can grow over time.

## How Presets Are Referenced in Block Markup

### Attribute-level presets (VB-verified)

Top-level `groupPreset` key (singular, not plural):

```json
{
  "title": {"innerContent": {"desktop": {"value": "My Heading"}}},
  "builderVersion": "5.1.1",
  "groupPreset": {
    "designTitleText": {
      "presetId": ["<heading-h1>"],
      "groupName": "divi/font"
    }
  }
}
```

**Known groupId → groupName mappings (VB-verified):**

| groupId | groupName | Used for |
|---------|-----------|----------|
| `designTitleText` | `divi/font` | Heading/title font (Heading, Blurb, Accordion, etc.) |
| `designText` | `divi/font-body` | Body text font (Text, Blurb, etc.) |
| `button` | `divi/button` | Button styling (Button, CTA, etc.) |
| `module.decoration.spacing` | `divi/spacing` | Module-level spacing (margin/padding on the module wrapper) — Composable Settings, 5.4.0+ *(VB-verified 2026-05-04)* |
| `title.decoration.spacing` | `divi/spacing` | Inner-element spacing on Heading's title — Composable Settings, 5.4.0+ *(VB-verified 2026-05-04)* |
| `content.decoration.spacing` | `divi/spacing` | Inner-element spacing on Text's content — Composable Settings, 5.4.0+ *(VB-verified 2026-05-04)* |

**`divi/spacing` shares one bucket for both module-level and inner-element-level spacing** — distinguished by the dotted-path `groupId`. A `divi/spacing` preset created from the module-level Spacing panel (`module.decoration.spacing`) and one created from a Composable Settings inner-element panel (`title.decoration.spacing`) both land in the same `et_divi_builder_global_presets_d5.group["divi/spacing"].items` map; the user UI surfaces them in the same "Spacing" preset list. The attr nesting under `attrs` MUST mirror the `groupId` path — a `title.decoration.spacing` preset's `attrs` is `{title: {decoration: {spacing: {...}}}}`, NOT `{module: {decoration: {spacing: {...}}}}`.

> Other Composable Settings groups likely follow the same dotted-path pattern but only the three above are VB-verified to date. Treat any new dotted slot key as VB-canonical only after observing it in a VB-saved preset.

**VB preset-apply semantics (Divi 5.10.1, corrected matrix verified 2026-08-13).** The exact `divi/heading` spacing results are `module.decoration.spacing` `{first-apply: strip, replacement: keep}` and `title.decoration.spacing` `{first-apply: keep, replacement: keep}`. Every replacement used a fresh distinguishable inline margin while preset A remained bound; both inner-title actions used their own fresh values. The kept values persisted through full VB reloads and matched authenticated frontend styles. This proves that inline stripping varies by exact slot and slot history; do not infer behavior for other modules or dotted paths. For MCP writes, review which local values should remain versus yield to the preset; see [Consolidation workflow](#consolidation-workflow).

Multiple attribute presets can be combined on one module:
```json
"groupPreset": {
  "designTitleText": {"presetId": ["heading-preset-id"], "groupName": "divi/font"},
  "designText": {"presetId": ["body-preset-id"], "groupName": "divi/font-body"}
}
```

### Preset Stacking (VB-verified)

Use distinct priorities when two presets set the same property and the winner matters. On Divi 5.20.0, two Buttons used the same two equal-priority element presets in opposite orders. In both the Builder and frontend, the first Button's stack order decided the winning padding for both Buttons. Reversing the first Button's order changed both results.

For group presets, `presetId` accepts an array. This example combines two presets that supply different properties:

```json
"groupPreset": {
  "designTitleText": {"presetId": ["<heading-h2>", "<heading-light>"], "groupName": "divi/font"}
}
```
Heading H2 supplies the size, weight and line height. Heading Light supplies the color. Resolve `<role-key>` placeholders from `.claude/design-system.json`.

**Color modifier presets** are designed for stacking on dark backgrounds. Standard presets inherit page-context color (dark on light) — only stack the Light modifier when the section has a dark bg:

| Dark background heading | `"presetId": ["<size-preset>", "<heading-light>"]` |
|------------------------|-----------------------------------------------|
| Dark background body text | `"presetId": ["<text-preset>", "<text-light>"]` |

### Composable Settings — `dynamicOptionGroups` activation flag (5.4.0+) *(VB-verified 2026-05-04)*

Divi 5.4.0 introduced **Composable Settings** — per-element inner styling panels (Design Tab → "Heading Text" → Spacing on a Heading module, Design Tab → "Text" → Spacing on a Text module, etc.). To activate the inner-element panel for a given attribute group, the block must carry a `dynamicOptionGroups` top-level key (sibling of `module`, `title`, `content`, etc.) with a boolean leaf flag.

```json
{
  "module": {"decoration": {"spacing": {"desktop": {"value": {"margin": {"top": "70px", "bottom": "70px", "syncVertical": "on", "syncHorizontal": "off"}}}}}},
  "title": {
    "innerContent": {"desktop": {"value": "Your Title"}},
    "decoration": {"spacing": {"desktop": {"value": {"margin": {"top": "60px", "bottom": "60px", "syncVertical": "on", "syncHorizontal": "off"}}}}}
  },
  "builderVersion": "5.4.0",
  "dynamicOptionGroups": {
    "designTitleText": {"title": {"decoration": {"spacing": true}}}
  }
}
```

The `dynamicOptionGroups` tree mirrors the activated attr path: `designTitleText.title.decoration.spacing = true` activates the inner-element spacing panel under "Heading Text". Without this flag, VB does not surface the values in its UI even though they may render. **The flag travels with VB-saved presets** — preserved in both `attrs` and `styleAttrs`.

**`dynamicOptionGroups` is in the `preset_reassign` reserved-keys list** — strip-inline never removes it (`diviops-agent.php:strip_reserved_keys()`).

### Binding a Composable Settings preset to a block — dotted slot keys *(VB-verified 2026-05-04)*

When a `divi/spacing` (or any Composable Settings) group preset is bound to a block via VB, the block's `groupPreset` map uses the **dotted attribute path as the slot key** (matching the preset's `groupId`):

```json
"groupPreset": {
  "title.decoration.spacing": {
    "presetId": ["<spacing-preset-uuid>"],
    "groupName": "divi/spacing"
  }
}
```

Both the slot key (`title.decoration.spacing`) and the preset's `groupId` use the same dotted path — they must match for VB to resolve the binding. Multiple Composable Settings slots can coexist on one module:

```json
"groupPreset": {
  "designTitleText": {"presetId": ["<font-preset>"], "groupName": "divi/font"},
  "title.decoration.spacing": {"presetId": ["<spacing-preset>"], "groupName": "divi/spacing"},
  "module.decoration.spacing": {"presetId": ["<wrapper-spacing-preset>"], "groupName": "divi/spacing"}
}
```

### Cascade gotcha — inline-attr stripping behavior on preset apply *(partially VB-verified 2026-05-04, rule incomplete)*

Local attrs normally override group-preset attrs, which override module-preset attrs. An implicit group default participates at the group layer, not below an explicit module preset; see [Cascade order](#cascade-order). Whether inline attrs are present at all after a VB preset-apply action is a **separate, behavior-dependent question** that we have NOT fully characterized.

**Confirmed observations on a Heading with `title.decoration.spacing.margin`:**

| Step | Inline attr before | Action | Inline attr after | Visible result |
|---|---|---|---|---|
| 1 | 60px (set in VB Spacing panel) | Apply MCP-authored preset (73px) via VB dropdown | **Still 60px** (NOT stripped) | 60px (inline wins) |
| 2 | 60px (still present from step 1) | Apply VB-authored preset (80px) via VB dropdown | **GONE** (stripped) | 80px (groupPreset Pass A wins) |

VB stripped the inline attr in step 2 but not step 1. **Why is unclear.** Possible factors:
- Step 1 added a NEW group-preset binding (slot was empty); step 2 REPLACED an existing binding
- The MCP-authored preset (step 1) had `renderAttrs` populated (full-mirror); the VB-authored preset (step 2) had no `renderAttrs` (VB-canonical 2-bucket shape)
- Some other UI state we haven't isolated

**Treat this as Divi 5.4.0 preset behavior that is not yet fully matured** — verify the inline-strip outcome empirically when the cascade resolution matters. Don't rely on "VB always strips inline" or "VB never strips inline" — both are false in different scenarios.

**Cascade resolution when only Pass A class CSS competes** *(VB-verified 2026-05-04)*. When inline attrs are absent and a VB-saved spacing preset (no `renderAttrs`) is applied:
- Pass B (instance class `.et_pb_heading_0`) emits NO rule for the inner-element margin
- Two Pass A rules compete with equal specificity (`0,2,2`):
  - `.preset--module--divi-heading--<uuid>` (from `modulePreset`)
  - `.preset--group--divi-heading--divi-spacing--<modhash>--<uuid>` (from `groupPreset`)
- **The `groupPreset` rule emits AFTER the `modulePreset` rule in the stylesheet**, so it wins by source-order on equal specificity
- Net effect: `groupPreset` value beats `modulePreset` value, matching the documented cascade order even though it's resolved via stylesheet ordering rather than CSS specificity

**Implication for diviops authoring**: attaching a preset does not imply permission to remove local settings. Preserve approved exceptions; deliberate adoption requires review of the exact overlapping style paths, including responsive/hover states. Do not depend on VB's strip-on-apply behavior. `diviops_preset_reassign` with `strip_inline=true` removes strictly equal leaves under the guards below, not differing overrides. `module_update` stores `null` as a value, not an unset instruction; see [Consolidation workflow](#consolidation-workflow) for the current removal limit.

### Inner-element vs module-level spacing emission *(VB-verified 2026-05-04)*

Composable Settings nested-spacing emits CSS on a **different DOM selector** than module-level spacing — the two are not redundant:

| Path | Selector (Heading example) | `!important`? |
|---|---|---|
| `module.decoration.spacing.margin` | `.et_pb_heading_0` (module wrapper) | yes |
| `title.decoration.spacing.margin` | `.et_pb_heading_0 .et_pb_heading_container h1...h6` (inner heading element) | no |

| Path | Selector (Text example) | `!important`? |
|---|---|---|
| `module.decoration.spacing.padding` | `.et_pb_text_0` (module wrapper) | yes |
| `content.decoration.spacing.padding` | `.et_pb_text_0 .et_pb_text_inner` (inner text container) | no |

Module-level uses `!important`; nested-element-level does NOT — downstream selectors can override the inner-element rule more easily than the wrapper rule. Keep this in mind when stacking spacing presets that target both layers.

### Known group-bucket inventory *(VB-verified 2026-05-04)*

The `et_divi_builder_global_presets_d5.group` map carries one bucket per `groupName`. VB-confirmed buckets (5.4.0):

| `groupName` | Slot identity (`groupId`) shape | Notes |
|---|---|---|
| `divi/font` | Short identifier (`designTitleText`) | Heading/title typography |
| `divi/font-body` | Short identifier (`designText`) | Body text typography |
| `divi/button` | Short identifier (`button`) | Button group preset |
| `divi/spacing` | Dotted attribute path (`module.decoration.spacing`, `title.decoration.spacing`, `content.decoration.spacing`) | Composable Settings spacing — module-level AND inner-element-level share this bucket |

Other group buckets (`divi/border`, etc.) likely exist but are not yet VB-verified in this project. Always observe a VB-saved preset before asserting a new bucket's existence.

### Module-level presets

Top-level `modulePreset` key:
```json
{"modulePreset": ["preset-uuid"], "builderVersion": "5.1.1"}
```
- `["default"]` or `["_initial"]` — use the module type's default preset
- `["uuid"]` — use a specific preset by ID
- Omit entirely to use the default preset

### Cascade order
For matching stored paths, local attrs override group-preset attrs, which override module-preset attrs. A bucket default can supply its layer when no explicit binding is present: **an implicit group default can override an explicit module preset**. Do not place every default below every explicit preset. Computed CSS and responsive/state behavior still require verification for the selected module and property.

## oa Design System — Design Tokens

> **Token names are canonical; values are reference.** The token names (`gcid-oa-primary-500`, `gvid-oa-size-h1`) and structure (3 color families, 15 font sizes, 13 spacings, 6 radii) are the canonical target every project should create during bootstrap. The hex/clamp values below are from a reference project — your project's actual values depend on its brand colors and are set during bootstrap Step 2. Inspect live values via `diviops_variable_list`.

### Naming convention
The reference catalog below uses explicit `oa`-prefixed IDs for collision avoidance. Existing Divi-created variables may instead have UUID-style IDs and only carry the `oa-*` meaning in `label`; `diviops_variable_list.prefix` filters IDs only, so audit semantic `oa` tokens by listing the relevant `type` and checking returned labels unless explicit `gcid-oa-*` / `gvid-oa-*` IDs are known to exist.

### Colors (35 variables)

3 color families × 11 shades (50-950) + white + black:

| Family | Base (500) | ID pattern |
|--------|-----------|------------|
| Primary (teal green) | `#3a7a6a` | `gcid-oa-primary-{shade}` |
| Secondary (gold) | `#d09b32` | `gcid-oa-secondary-{shade}` |
| Neutral (stone) | `#78716b` | `gcid-oa-neutral-{shade}` |

Shades: 50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950

Plus: `gcid-oa-white` (#ffffff), `gcid-oa-black` (#000000)

### Numbers — Font Sizes (15 variables)

| Token ID | Label | Value |
|----------|-------|-------|
| `gvid-oa-size-h1` | oa Heading H1 | `clamp(30px, 8vw, 100px)` |
| `gvid-oa-size-h1-small` | oa Heading H1 Small | `clamp(26px, 8vw, 80px)` |
| `gvid-oa-size-h2` | oa Heading H2 | `clamp(26px, 4vw, 40px)` |
| `gvid-oa-size-h2-small` | oa Heading H2 Small | `clamp(20px, 4vw, 30px)` |
| `gvid-oa-size-h3` | oa Heading H3 | `clamp(20px, 4vw, 30px)` |
| `gvid-oa-size-h3-small` | oa Heading H3 Small | `clamp(18px, 4vw, 24px)` |
| `gvid-oa-size-h4` | oa Heading H4 | `clamp(20px, 4vw, 24px)` |
| `gvid-oa-size-h4-small` | oa Heading H4 Small | `clamp(18px, 4vw, 20px)` |
| `gvid-oa-size-h5` | oa Heading H5 | `clamp(18px, 4vw, 20px)` |
| `gvid-oa-size-h5-small` | oa Heading H5 Small | `clamp(16px, 4vw, 18px)` |
| `gvid-oa-size-h6` | oa Heading H6 | `clamp(16px, 4vw, 18px)` |
| `gvid-oa-size-h6-small` | oa Heading H6 Small | `clamp(14px, 4vw, 16px)` |
| `gvid-oa-size-text` | oa Text Standard | `clamp(14px, 4vw, 16px)` |
| `gvid-oa-size-text-small` | oa Text Small | `clamp(12px, 4vw, 14px)` |
| `gvid-oa-size-text-big` | oa Text Big | `clamp(16px, 4vw, 20px)` |

### Numbers — Line Heights (3 variables)

| Token ID | Label | Value |
|----------|-------|-------|
| `gvid-oa-lh-tight` | oa Line Height Tight | `1.1em` |
| `gvid-oa-lh-normal` | oa Line Height Normal | `1.5em` |
| `gvid-oa-lh-relaxed` | oa Line Height Relaxed | `1.7em` |

### Numbers — Spacings (13 variables)

| Token ID | Label | Value |
|----------|-------|-------|
| `gvid-oa-space-1` | oa Space 1 | `0.25rem` |
| `gvid-oa-space-2` | oa Space 2 | `0.5rem` |
| `gvid-oa-space-3` | oa Space 3 | `0.75rem` |
| `gvid-oa-space-4` | oa Space 4 | `1rem` |
| `gvid-oa-space-5` | oa Space 5 | `1.25rem` |
| `gvid-oa-space-6` | oa Space 6 | `1.5rem` |
| `gvid-oa-space-7` | oa Space 7 | `1.75rem` |
| `gvid-oa-space-8` | oa Space 8 | `2rem` |
| `gvid-oa-space-9` | oa Space 9 | `2.25rem` |
| `gvid-oa-space-10` | oa Space 10 | `2.5rem` |
| `gvid-oa-space-11` | oa Space 11 | `2.75rem` |
| `gvid-oa-space-12` | oa Space 12 | `3rem` |
| `gvid-oa-space-16` | oa Space 16 | `4rem` |

### Numbers — Border Radii (6 variables)

| Token ID | Label | Value |
|----------|-------|-------|
| `gvid-oa-rounded` | oa Rounded | `0.25rem` |
| `gvid-oa-rounded-lg` | oa Rounded LG | `0.5rem` |
| `gvid-oa-rounded-xl` | oa Rounded XL | `0.75rem` |
| `gvid-oa-rounded-2xl` | oa Rounded 2XL | `1rem` |
| `gvid-oa-rounded-3xl` | oa Rounded 3XL | `1.5rem` |
| `gvid-oa-rounded-full` | oa Rounded Full | `999px` |

## oa Design System — Attribute-Level Presets

> **Canonical target model**: The preset names, role keys, and token references below define the **target state** every oa design system project should bootstrap toward. The preset UUIDs are site-specific — resolve via `.claude/design-system.json` or `diviops_preset_audit`. Projects that haven't bootstrapped yet won't have these presets; the agent falls back to inline styling.

### Heading Presets (`divi/font`, groupId: `designTitleText`)

| Preset | Role key | Weight | Size variable | Line Height variable |
|--------|----------|--------|--------------|---------------------|
| oa Heading H1 | `heading-h1` | 800 | `gvid-oa-size-h1` | `gvid-oa-lh-tight` |
| oa Heading H1 Small | `heading-h1-small` | 800 | `gvid-oa-size-h1-small` | `gvid-oa-lh-tight` |
| oa Heading H2 | `heading-h2` | 700 | `gvid-oa-size-h2` | `gvid-oa-lh-tight` |
| oa Heading H2 Small | `heading-h2-small` | 700 | `gvid-oa-size-h2-small` | `gvid-oa-lh-tight` |
| oa Heading H3 | `heading-h3` | 700 | `gvid-oa-size-h3` | `gvid-oa-lh-tight` |
| oa Heading H3 Small | `heading-h3-small` | 600 | `gvid-oa-size-h3-small` | `gvid-oa-lh-tight` |
| oa Heading H4 | `heading-h4` | 600 | `gvid-oa-size-h4` | `gvid-oa-lh-tight` |
| oa Heading H4 Small | `heading-h4-small` | 600 | `gvid-oa-size-h4-small` | `gvid-oa-lh-normal` |
| oa Heading H5 | `heading-h5` | 600 | `gvid-oa-size-h5` | `gvid-oa-lh-normal` |
| oa Heading H5 Small | `heading-h5-small` | 600 | `gvid-oa-size-h5-small` | `gvid-oa-lh-normal` |
| oa Heading H6 | `heading-h6` | 600 | `gvid-oa-size-h6` | `gvid-oa-lh-normal` |
| oa Heading H6 Small | `heading-h6-small` | 500 | `gvid-oa-size-h6-small` | `gvid-oa-lh-normal` |

### Body Text Presets (`divi/font-body`, groupId: `designText`)

| Preset | Role key | Size variable | Line Height variable | Notes |
|--------|----------|--------------|---------------------|-------|
| oa Text Standard | `text-standard` | `gvid-oa-size-text` | `gvid-oa-lh-relaxed` | Weight from global default |
| oa Text Small | `text-small` | `gvid-oa-size-text-small` | `gvid-oa-lh-normal` | Weight from global default |
| oa Text Big | `text-big` | `gvid-oa-size-text-big` | `gvid-oa-lh-relaxed` | Weight from global default |

### Color Override Presets (color only — compose with size presets)

| Preset | Role key | groupName | groupId | Color |
|--------|----------|-----------|---------|-------|
| oa Heading Light | `heading-light` | `divi/font` | `designTitleText` | `gcid-oa-white` |
| oa Text Light | `text-light` | `divi/font-body` | `designText` | `gcid-oa-white` (body + link) |

These are **color modifiers** — stack with a size preset when content is on a dark background. Standard presets intentionally omit color (inherits from page context), so most sections need no stacking. Only stack the Light preset for occasional dark sections.

### Button Presets (`divi/button`, groupId: `button`)

| Preset | Role key | Background | Text Color | Border / Radius |
|--------|----------|-----------|------------|-----------------|
| oa Button Primary | `button-primary` | `gcid-oa-primary-500` | `gcid-oa-white` | border: none, radius: `gvid-oa-rounded-xl` |
| oa Button Primary Outline | `button-primary-outline` | transparent | `gcid-oa-primary-500` | 1px `gcid-oa-primary-500`, radius: `gvid-oa-rounded-xl` |
| oa Button Secondary | `button-secondary` | `gcid-oa-secondary-500` | `gcid-oa-white` | border: none, radius: `gvid-oa-rounded-xl` |
| oa Button White | `button-white` | `gcid-oa-white` | `gcid-oa-neutral-900` | border: none, radius: `gvid-oa-rounded-xl` |

All button presets store visual styling at the **sibling-level** paths (`button.decoration.{font, background, border, boxShadow}`) — VB-verified Divi 5.4.0. **Padding lives on a scope-dependent path:** `module.decoration.spacing.padding` for inline buttons and `divi/button` module presets, `button.decoration.spacing.padding` for `divi/button` group presets (the `presetGroup` render path at `ButtonModule.php:633-644` merges the latter into module spacing via `array_replace_recursive`). No `enable: "on"` flag is required at `button.decoration.button.desktop.value` for custom styling to render. Render-relevant keys at that deep path are limited to `enable` (whose `"off"` value triggers a destructive *migration* — never write it without intent), `icon.*` (visible icon configuration), `padding` (icon-spacing gate, **not** a visible-padding emitter), and `alignment` (deprecated input forwarded to `decoration.sizing.alignment`). The `icon.enable: "off"` setting is what suppresses the default hover arrow on these presets.

### Hover-padding gate on Button group presets — broad scope, upstream-tracked

> **Scope correction (2026-05-04):** earlier framing called this a "narrow icon-off + chained-spacing-group" bug. **It is not narrow.** Empirically verified on Divi 5.4.0 via `file_put_contents` instrumentation of `spacing_icon_hover_style_declaration`: the gate misfires for **every `divi/button` group preset's Pass-A render** that doesn't carry `button.decoration.button.desktop.value.padding`, regardless of icon state, regardless of whether spacing is chained. Including Divi's auto-applied bucket-default group preset, which means **nearly every button on a fresh Divi 5 site** is affected unless workaround is applied. Tracked at the upstream-tracking issue (re-test on every Divi theme bump).

**The bug.** The gate at `Packages/Module/Options/Button/Style/StyleDeclarations.php:158-170` (`spacing_icon_hover_style_declaration`) emits `:hover{padding:0.3em 1em !important}` against the group-preset selector when `'off' === $enable && ! $has_desktop_padding`. For `presetGroup` Pass-A renders, `attrsFilter` at `ButtonModule.php:842` calls `ModuleUtils::remove_button_icon_attr_value` to strip the `icon` key (ET's stated reason: icon styles need spacing-group attrs unavailable at preset level). With `attrValue.icon` stripped, the gate falls through to `defaultAttrValue.icon.enable` — which in the Pass-A pipeline arrives as the literal string `"off"`, NOT from `_all_modules_default_render_attributes.php` (which has `"on"` at lines 436-448). Source of the synthesized `"off"` default is unidentified inside ET's render pipeline. The gate fires, the rule emits with selector `body #page-container .et_pb_section .preset--group--divi-button--divi-button--{token}--{presetId}:hover` (specificity `0,3,2`), and at hover it outranks the module preset's longhand padding rule (`0,2,0`) → padding collapses to ~`4.2px / 14px`.

**The bypass.** Add ONE single-corner value to the group preset's `button.decoration.button.desktop.value.padding`. Any single corner — value irrelevant; just flips `$has_desktop_padding` to `true` and the gate skips. Visible padding still comes from `module.decoration.spacing.padding` (module-preset path) or `button.decoration.spacing.padding` (group-preset path); the bypass corner has no rendering effect.

**The cleanest site-wide fix:** patch the bucket-default `divi/button` group preset (whatever Divi flagged `is_default: true` on this bucket — typically named "Button 1" with id around `xi0l0od6dn`) to carry the bypass corner once. One preset edit fixes every plain `modulePreset`-only button on the site without per-button bindings. Skip if the site uses custom `groupPreset.button` bindings on every button (then apply per-preset).

**Workable patterns** (any one avoids the gate, listed in order of preference):

0. **Site-wide bucket-default bypass** *(strongly preferred for production sites)* — patch the `divi/button` bucket-default group preset (the one with `is_default: true`) to carry a single corner: `button.decoration.button.desktop.value.padding.top: "0px"`. Eliminates the gate rule from per-post CSS for every plain `modulePreset`-only button site-wide. Single preset edit, zero per-button changes, zero rendering-side effects (the corner value never paints — it's gate-bypass only). Does not affect buttons that explicitly bind a custom `groupPreset.button` (those use their own preset, which separately needs the bypass — see pattern 2).

1. **Padding inline on the instance** — set `attrs.module.decoration.spacing.padding` on each button instance. The per-instance render pass merges it correctly. Empirically verified clean on Divi 5.3.3. Use when patterns 0 and 2 aren't viable (e.g. one-off override on a specific button).
2. **Padding inside the button group preset itself** (preferred for consolidation, **two-attr recipe**) — write padding on the `divi/button` group preset rather than chaining a separate `divi/spacing` preset. **Two attrs, two distinct roles** (VB-verified Divi 5.4.0):
    - **Visible-emit:** `button.decoration.spacing.desktop.value.padding` — the `spacing` styleProp pass at `ButtonModule.php:660-689` reads this in `presetGroup` mode (merged into module spacing via `array_replace_recursive` at lines 633-644) and emits the actual `padding: …` declarations against `_wrapper preset…, _wrapper preset…:hover`. This is what paints the button.
    - **Gate-bypass:** `button.decoration.button.desktop.value.padding` — any single corner makes `$has_desktop_padding` true at `StyleDeclarations.php:153-156` and skips the hover-gate's `0.3em 1em !important` fallback at line 160. Values here never emit visible CSS — they only flip the gate.

   **Both are required** when `icon.enable: "off"` and the visible padding lives in this preset. Writing only the deep-path attr produces a button with no visible padding (the recipe values are silently dropped — the spacing styleProp pass never sees them); writing only `button.decoration.spacing.padding` triggers the hover-gate and clobbers it on hover. Write the same per-corner values to both paths so the gate-bypass and the emitter agree:

```json
{
  "button": {
    "decoration": {
      "button": {
        "desktop": {
          "value": {
            "icon": {"onHover": "on", "enable": "off"},
            "padding": {
              "top": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-2\",\"settings\":{}}})$",
              "bottom": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-2\",\"settings\":{}}})$",
              "left": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-4\",\"settings\":{}}})$",
              "right": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-4\",\"settings\":{}}})$",
              "syncVertical": "on",
              "syncHorizontal": "on"
            }
          }
        }
      },
      "spacing": {
        "desktop": {
          "value": {
            "padding": {
              "top": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-2\",\"settings\":{}}})$",
              "bottom": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-2\",\"settings\":{}}})$",
              "left": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-4\",\"settings\":{}}})$",
              "right": "$variable({\"type\":\"content\",\"value\":{\"name\":\"gvid-oa-space-4\",\"settings\":{}}})$",
              "syncVertical": "on",
              "syncHorizontal": "on"
            }
          }
        }
      }
    }
  }
}
```

   Pair with `diviops_meta_flush_cache` for any pages referencing the preset; the gate's `!important` rule (and the visible-emit rule) live in the per-post compiled CSS at `wp-content/et-cache/{post_id}/`, not in the preset JSON. (Note: Divi's VB does not currently draw a Spacing sub-panel under "Design → Button" for the deep-path attr even though the Composable Settings registry flags it, so the gate-bypass slot is reachable only via MCP. The visible-emit slot at `button.decoration.spacing.padding` is reachable from VB's standard Spacing panel under the button group.)

3. **Fold to a module preset** — when an entire button "look" is unique to one design context and won't be reused as a `groupPreset.button`, save it as a `divi/button` module preset (single inline-attrs bag, referenced via `modulePreset` not `groupPreset`). The module-preset render pass merges all scopes correctly and the gate never trips. Heavier than patterns 1 or 2; reach for it only when group-preset reuse isn't a goal.

**Where else to watch (unverified — audit candidates).** The narrow shape of this bug — a per-module declarator gates on cross-scope state, and the per-group CSS pass renders that group in isolation — could exist on other modules whose decoration tree has an enable/disable toggle. Verified so far: only the button-icon path. Suspected candidates pending audit:

- `divi/blurb` `imageIcon.advanced.useIcon` toggle paired with a sibling spacing group preset
- `divi/icon` border-on-icon toggle paired with a sibling border group preset
- `divi/image` border-radius via group preset paired with sizing chain (related but distinct from the verified rendering quirk: `divi/image` border-radius supplied by a preset alone — module preset OR Attribute-level preset — does not render unless reinforced inline; see the Image entry in [module-formats.md Exceptions Quick Reference](module-formats.md#exceptions-quick-reference))
- Per-module submit/CTA buttons with embedded icon controls (`post-nav`, `blog` read-more, `signup` submit)

When discovered, add to this list with the gate's source-file:line. Until verified, treat the analogous chain (toggle in one group, render-path-affected attr in a sibling group) as suspect.

### Module-Level Component Presets

| Preset | Role key | Module | Key styling |
|--------|----------|--------|-------------|
| oa Dark Section | `section-dark` | `divi/section` | bg: `gcid-oa-neutral-900`, padding: `gvid-oa-space-16` (tablet: `gvid-oa-space-12`) |
| oa Glass Card | `card-glass` | `divi/group` | bg: `gcid-oa-white` @ 5% opacity, border: 1px `gcid-oa-neutral-700`, radius: `gvid-oa-rounded-2xl`, padding: `gvid-oa-space-8` |
| oa Icon Badge | `icon-badge` | `divi/icon` | bg: `gcid-oa-primary-50`, radius: `gvid-oa-rounded-xl`, padding: `gvid-oa-space-3`, color: `gcid-oa-primary-500`, size: 32px |

Referenced via `modulePreset` (not `groupPreset`):
```json
{"modulePreset": ["<section-dark>"], "builderVersion": "5.1.1"}
```

### MCP Generation Examples

> Replace `<role-key>` placeholders with the actual UUID from `.claude/design-system.json` (e.g. `<heading-h1>` → look up `presets.heading-h1.id`).

**Heading with preset (zero inline font styling):**
```html
<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"Page Title"}}},"builderVersion":"5.1.1","groupPreset":{"designTitleText":{"presetId":["<heading-h1>"],"groupName":"divi/font"}}} /-->
```

**Text with preset:**
```html
<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Body text here.</p>"}}},"builderVersion":"5.1.1","groupPreset":{"designText":{"presetId":["<text-standard>"],"groupName":"divi/font-body"}}} /-->
```

**Heading with stacked presets (size + color on dark bg):**
```html
<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"White Heading"}}},"builderVersion":"5.1.1","groupPreset":{"designTitleText":{"presetId":["<heading-h2>","<heading-light>"],"groupName":"divi/font"}}} /-->
```
H2 size + Heading Light color — no inline font attrs needed at all.

**Button with preset (zero inline button styling):**
```html
<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Get Started"}}}},"builderVersion":"5.1.1","groupPreset":{"button":{"presetId":["<button-primary>"],"groupName":"divi/button"}}} /-->
```

> **Button innerContent format**: value must be `{"text": "..."}` object, NOT a plain string. A plain string renders as an invisible/empty button.

**Section with module preset:**
```html
<!-- wp:divi/section {"modulePreset":["<section-dark>"],"builderVersion":"5.1.1"} -->
```

### Color Variable Opacity

The `settings.opacity` field (0-100) on color variables controls alpha transparency:
```json
"$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-oa-white\",\"settings\":{\"opacity\":5}}})$"
```
This renders as `rgba(255,255,255,0.05)`. Used by the oa Glass Card preset for semi-transparent backgrounds.

### MCP Endpoints for Presets

- `GET /diviops/v1/preset/list` — Read all presets (D5 + legacy)
- `GET /diviops/v1/preset/audit` — Audit with referenced/unreferenced analysis
- `GET /diviops/v1/preset/scan-orphans` — List UUIDs referenced in pages but missing from the D5 registry; separates dangling orphans from D4-legacy candidates
- `POST /diviops/v1/preset/cleanup` — Remove orphans, rename, dedup (dry_run default)
- `POST /diviops/v1/preset/create` — Create a new preset (module or group). Supported module types include `divi/button`, `divi/heading`, `divi/text`, `divi/blurb`, `divi/section`, `divi/row`, `divi/column`, `divi/group`, and any other type Divi tracks in the D5 registry. The `attrs` shape differs by `type`: `module` uses the **full module top-level attrs tree** (e.g. `{module: {decoration: {...}}, content: {...}}`); `group` uses the **fragment for that attribute group only** (e.g. `{title: {decoration: {font: {...}}}}` for a font preset on a heading's designTitleText slot). Response payload returns the created UUID as `preset.id` (nested under a `preset` object)
- `POST /diviops/v1/preset/update` — Update single preset (name, attrs)

> **MCP-authoring of Composable Settings group presets** *(VB-verified 2026-05-04 except where noted)*:
> - ✅ **VB recognizes MCP-authored `divi/spacing` group presets with dotted `groupId`** — they appear in VB's preset dropdown for the matching slot
> - ✅ **VB binds them correctly** to a block via `groupPreset.<dotted-path>.presetId`
> - ✅ **Pass A preset-class CSS emits with the canonical selector format** (`.preset--group--divi-heading--divi-spacing--<modhash>--<uuid>`) matching VB-authored equivalents
> - ✅ **Applying the preset doesn't trigger a registry rewrite** — the MCP-written record (including full-mirror `renderAttrs`) survives the VB-side bind unchanged
> - ✅ **MCP-authored binding round-trips through a VB save unchanged** — verified on a fresh, no-inline Heading bound to `groupPreset["title.decoration.spacing"].presetId: ["yjh59i25br"]` via `section_replace`. Open in VB → save without edits → block markup re-emerges with identical keys/values (only JSON key order differs); rendered class and 80px CSS are preserved. **Implication: MCP can author Composable Settings preset bindings programmatically without depending on the user to "fix" them in VB**, provided the slot key is written in the canonical dotted-flat shape (see write-tool gotcha below).
> - ⚠️ **<!-- UNVERIFIED --> Whether VB rewrites the preset record on a direct preset edit-and-save** (preset manager → edit preset → save) is **not yet tested**. If VB strips MCP's full-mirror `renderAttrs` on resave, MCP-authored presets become byte-equivalent to VB-authored after the first user-driven preset edit. Test plan: open the preset in VB's preset manager, save without changes, dump and diff against pre-edit.
> - **Practical implication today**: MCP can author `divi/spacing` group presets and the user can apply them in VB without runtime issues. The corrected Divi 5.10.1 Heading matrix stripped inline only for module-level first apply; module-level replacement and both tested inner-title histories kept their freshly seeded inline values. Headless writes must explicitly review retained overrides versus intended preset ownership, not clear them unconditionally. Other modules, dotted slots, and older versions remain outside this proof; see [Consolidation workflow](#consolidation-workflow).

> **`module_update` literal-dot key syntax for Composable Settings slots** *(verified 2026-05-04)*: by default `diviops_module_update` parses `attrs` keys as dot-notation paths. Composable Settings preset slots use **literal-dot keys** like `groupPreset["title.decoration.spacing"]` where the dots are part of the key, not path separators. Escape inner dots with `\.` to embed them literally:
>
> ```jsonc
> // ✅ CORRECT — backslash-escape the literal dots inside the slot key:
> {
>   "groupPreset.title\\.decoration\\.spacing.presetId":  ["yjh59i25br"],
>   "groupPreset.title\\.decoration\\.spacing.groupName": "divi/spacing"
> }
> // produces: "groupPreset": {"title.decoration.spacing": {"presetId": ["yjh59i25br"], "groupName": "divi/spacing"}}
>
> // ❌ WRONG — without the escape, dots split the path into nested objects:
> {"groupPreset.title.decoration.spacing.presetId": ["yjh59i25br"]}
> // produces: "groupPreset": {"title": {"decoration": {"spacing": {"presetId": [...]}}}} — silently ignored by Divi at render time
> ```
>
> The same pattern applies to all Composable Settings slots (`module\.decoration\.spacing`, `content\.decoration\.spacing`, etc.). Plain paths without literal dots — `modulePreset`, `dynamicOptionGroups.designTitleText.title.decoration.spacing`, `groupPreset.designTitleText.presetId` — work as always; the splitter only collapses `\.` when present, so the change is fully backward compatible.
- `POST /diviops/v1/preset/reassign` — Rewrite preset refs across pages from `old_uuid` → `new_uuid`. Covers both ref types: **module-level** (`attrs.modulePreset[...]`, stacked array) and **attribute-level** (`attrs.groupPreset.<slot>.presetId`). For group-bucket swaps, also rewrites **registry chain refs** (module-bucket `groupPresets.<slot>.presetId`; group-bucket `attrs.groupPreset.<slot>.presetId`). The `scope` param controls which ref types are walked:
  - `scope: "both"` (default) — auto-selects based on `new_uuid`'s bucket. Module and group identity are disjoint, so there's exactly one valid walk per swap
  - `scope: "module"` — walks `attrs.modulePreset` only. Rejects if `new_uuid` is a group preset
  - `scope: "group"` — walks `attrs.groupPreset.<slot>.presetId` + registry chain refs. Rejects if `new_uuid` is a module preset
  - Cross-bucket swaps (module preset ↔ group preset) are always rejected — writing a group UUID into a `modulePreset` array (or vice versa) would break rendering
  - Dry-run by default. **`modulePreset` array-form (`["uuid"]`) and `groupPreset.<slot>.presetId` scalar+array forms are both rewritten; legacy single-string `attrs.modulePreset: "uuid"` (D4-migrated content) is not rewritten — normalize to array form first if needed.**
  - `strip_inline: true` (default) — removes **strictly equal leaves at matching paths**, preserving differing values, unrelated branches and top-level reserved identity/binding keys. Module scope compares from the block root only when the post-swap `modulePreset` stack contains just `new_uuid`. Group scope resolves each target module/slot through Divi's `GlobalPresetItemGroup`, combining mapped `styleAttrs`, `attrs` and `renderAttrs`, and applies the same singular-stack guard per slot. Stacks retain inline values (`strip_skipped: "stacked_presets_present"`). Unresolvable slots retain inline values (`strip_skipped: "slot_unresolvable"`) and emit `summary.strip_advisory_per_slot["<module>::<slot>"]`; UUID swaps and resolvable neighboring slots still proceed. Set `strip_inline: false` for reference swaps only. This is equality-based deduplication, not a semantic design-only filter: inspect the preset bags and dry-run so matching content, behavior or other unapproved properties are not removed.
  - Response `summary` fields: `scope` (effective scope — `"module"` or `"group"` — resolved from the input `scope` + `new_uuid` bucket), `uuid_swaps` (total page-ref swaps), `module_swaps` / `group_swaps` (breakdown), `chain_swaps` (registry chain refs rewritten), `inline_stripped`, `details[]` (per-page breakdown with `module_swaps`/`group_swaps` subtotals + `modules[]` listing `ref_type`, `slot`, `action`), `chain_details[]` (per-registry-preset breakdown when chains were rewritten)
- `POST /diviops/v1/preset/delete` - Legacy `preset_id` deletes one preset with a default-only guard; `force:true` clears its default pointer, without reference checks. Do not confuse this with guarded exact-set deletion.

### Guarded exact-set deletion

Requires plugin capability `preset_delete_exact_v1`; older handlers ignore `dry_run` and can delete immediately. Never call an older handler as a preview. MCP refuses new safety parameters before dispatch when capability evidence is absent or unavailable.

For an explicitly reviewed removal set, use `preset_ids` (1-200 unique exact IDs) with `dry_run:true`. Review `data.plan.changes` and `data.registry_checksum`; apply the same IDs with `expected_registry_checksum` and `dry_run:false`. Default false alone does not authorize exact-set apply: the checksum is required. Defaults, references, unknown/ambiguous IDs, stale registry and incomplete evidence refuse; `force` never bypasses these safeguards. Legacy `preset_id` also gains zero-write preview on capable plugins, but not reference safety.

Reference checks cover all post content (including revisions and Theme Builder), postmeta, and canonical preset definitions/default pointers. They rerun on apply. Conservative occurrences and malformed/unsupported evidence refuse; limits are 10000 rows per table, 64 MiB combined content/meta bytes, nesting 64. Ordinary shortcodes, quoted prose and CSS selectors remain text. This does not prove functional duplication: there are no name, rename or dedup heuristics. Apply removes only the selected records in one canonical registry write with exact readback; other records/defaults/content and unsynchronized legacy stores remain unchanged. Keep other writers idle; there is no transaction, automatic rollback or cache flush. Source support is not installed-plugin/runtime qualification or permission to delete.

### Consolidation workflow

Choose the intent before changing bindings: **attach and preserve exceptions** retains differing local values; **adopt the preset's design** removes only approved overlapping style overrides; **extract a reusable style** creates a preset only when no suitable compatible preset exists, excluding instance content, links, identity and behavior. Review a per-property keep/remove decision, preserving unrelated styles and intentional responsive/state exceptions. Strict equality is not visual similarity: a literal and a variable reference that resolve to the same color are not interchangeable bindings.

**Equal to the target preset does not mean redundant in the effective design.** Inspect applicable group/default values before removing local styling. If a required local value protects against a different inherited value, use `strip_inline: false` for the reference swap and retain it; review any other removals separately through the existing subtree-replacement limits below. Reassignment has no per-property stripping allowlist and its dry-run does not prove visual equivalence. Do not change a shared default to make a local adoption pass.

**Bounded Divi 5.13 proof (2026-09-17, Free 1.5.24):** a Button module preset and local attrs both supplied `6px` corners. Equal-leaf stripping exposed the site's implicit Button group default of `0px`; the module-preset CSS still correctly emitted `6px`, but the group/default and merged instance CSS won. Retaining the local radius restored the intended corners on desktop and phone and survived native Builder saving. Heading/Button shared color updates, intentional phone/hover exceptions and native text edit/save/reopen also passed. This is a demonstrated default-precedence interaction, not a radius-emitter defect or general lossless-conversion guarantee. The retained radius remains instance-owned and will mask later preset radius changes.

Typical flow for normalizing repeated styling into a reusable preset, **when modules already share an existing preset UUID** (orphaned or otherwise):

1. `diviops_preset_scan_orphans` — identify UUIDs referenced in pages but missing from the registry (dangling deletions or D4-legacy refs)
2. Select an existing compatible preset; only if none fits, use `diviops_preset_create` with the agreed design-only attrs. Use the selected UUID (or returned `preset.id`) as `new_uuid`.
3. `diviops_preset_reassign` with `mode: "dry-run"` — preview which pages/modules would swap the orphan UUID → `new_uuid` and which inline attrs would be stripped
4. After approval, `diviops_preset_reassign` with `mode: "apply"` rewrites the scoped refs and eligible equal inline leaves via `parse_blocks` + `serialize_blocks`. Group swaps also rewrite registry chain refs; review that shared impact even when page IDs are bounded. Read back bindings and preserved exceptions, then verify responsive/hover appearance and native VB save/reopen within the approved proof.

**Purely-inline modules (no explicit preset UUID)** use existing module updates, not `old_uuid` reassignment; implicit defaults may still apply. There is no automatic batch converter. The manual workflow:

1. `diviops_page_get_layout` / `diviops_module_get` — identify exact modules and read their current attrs; inspect the candidate preset and agree which properties remain local.
2. Reuse a compatible preset, or create one from only the approved design settings if needed; never copy the entire seed module's attrs indiscriminately.
3. For each selected module, dry-run `diviops_module_update` with `attrs: { modulePreset: ["<preset.id>"] }`, or the canonical `groupPreset` slot paths above. Apply only within the approved scope with backup/readback. Retained inline values can mask later preset edits, even when equal today; report them rather than claiming full adoption.

**Exact-removal tool gap (source-checked):** `module_update` assigns each supplied path's value; `null` remains a stored key, and there is no dedicated unset-path parameter or atomic bind-and-unset operation. It can replace a supplied subtree, but omitting a child from that replacement is broader than leaf deletion: it requires a fresh complete subtree, preservation of every unrelated/content/behavior value and separate review of the replacement. Do not use null or an empty parent as a cleanup shortcut. If the approved adoption requires exact removal without a broader replacement, stop and report the gap rather than inventing a batch converter or claiming the preset owns the property.

**Attribute-level (`groupPreset`) consolidation** uses the implemented per-slot stripping and advisories above. Page refs are `attrs.groupPreset.<slot>.presetId`; registry chain refs are top-level `groupPresets.<slot>.presetId` for module-bucket presets and `attrs.groupPreset.<slot>.presetId` for group-bucket presets. Review `chain_details` as well as page changes. Differing overrides are intentionally retained; reassignment is not deliberate adoption of every preset property.

### Effective typography ownership

A preset reference and valid blocks do not prove that the preset controls the rendered text. Review effective ownership before diagnosing a preset-engine defect.

- Inspect the selected preset's actual size and line-height declarations for the intended slot and breakpoint/state. A body preset with only line-height does **not** establish font-size ownership; a role label is not property coverage.
- Inspect both module-level typography attrs and the HTML inside text content, including nested `p`/`span` styles. For example, `<span style="font-size:13px">Coverage note</span>` can retain local size ownership despite a body preset reference. Check the actual text element's computed style and winning/inherited declarations, not only the module wrapper.
- For deliberate adoption, remove only the reviewed overlapping property at its owning layer. Preserve text, links, unrelated styles, intentional local exceptions and implicit-default safeguards. Equal-leaf attr stripping does not remove a CSS declaration embedded in an HTML string. Editing that string requires fresh content and a reviewed replacement, not a blanket `style` removal or a `null` attr.
- After the scoped change, compare computed **font size and line height** before/after on representative desktop and phone text elements, including the retained exception. Record the viewport, intended role, actual owner, measurements and keep/remove decision. For fluid values, compare against the role at that viewport. A retained local size still masks later shared size changes; line-height can remain shared independently.

An offline CSS example does not qualify Divi-emitted CSS, persisted block/readback, implicit preset cascade or native VB save/reopen. Keep those live gates pending unless separately authorized and exercised.

### Shared-style rollout checkpoint

Use when a user wants central editing or an accepted design is being repeated
across a multi-page site. Do not infer this requirement for a one-off page.

- **Report actual coverage:** distinguish shared Theme Builder layouts, bound
  presets/tokens, and repeated page-local values. A generator or transformation
  script with one palette is not a shared WordPress design system. A preset
  UUID alone does not prove a property follows it; inspect inline overrides.
- **Propose the smallest useful shared set:** recurring button states,
  typography and surface roles are candidates. Keep page-specific composition,
  imagery, content and responsive exceptions local. Do not require an `oa`
  prefix, full catalog, registry cleanup or sitewide default changes.
- **Bound the migration:** identify exact roles, pages and existing consumers;
  obtain the necessary scope before changing shared definitions. Prefer a
  distinct reviewed role where updating an old preset would restyle pages
  outside the authorized batch. Preserve newer editorial changes.
- **Prove propagation, not just appearance:** audit identities and supported
  native paths; capture recovery; validate/dry-run; attach bindings and remove
  only the overrides intentionally superseded through the supported
  [consolidation workflow](#consolidation-workflow); preserve its exact-removal
  limits. Verify readback; when runtime verification is authorized, check native
  VB Save/reopen and the covered property's shared source. If a reversible
  preset-edit propagation test is authorized, check
  representative consumers, restore the reviewed value and verify again.
  Without that test, report structural binding evidence separately from an
  observed edit-propagation result. Never mutate shared styles merely to audit.

A page-local design experiment may legitimately precede consolidation. Record
that debt and its next checkpoint instead of silently copying overrides through
the whole site or calling the result centrally editable.

### When to Use Presets vs Inline Styles

**If you're starting a new project, presets are optional.** DiviOps generates polished pages using hardcoded values from [design-guide.md](design-guide.md) patterns without any preset setup. See [SKILL.md "First time on a project?"](../SKILL.md#first-time-on-a-project-start-here) for the shortest path.

**Consumption convention (generic Free native authoring):**

- **Tokens exist, but no manifest/preset system is trusted:** default to reviewed page-local literal values, not automatic token binding. For an existing-brand brief, prefer exact audited token/preset identities for suitable shared roles. A token can be audited independently of presets: no manifest or full bootstrap is needed. Review any unresolved role as a local-value choice or a separately approved minimum setup; do not guess or silently repair it.
- **Inspect before reuse:** names and manifests are discovery hints. Discover IDs with storage-only `diviops_preset_audit_storage` / `diviops_preset_list`, then call `diviops_preset_inspect` for the selected preset's type/slot, stored styles, storage ambiguity and known consumers. Join its direct `variable_references.ids` to `diviops_variable_list` for actual types and values; absent IDs remain unresolved. Read `coverage`: excluded surfaces and implicit/inherited usage mean zero references is never deletion approval. Older inspectors without these fields have unknown coverage. Do not run full `diviops_preset_audit` per row or search. Prefer exact-ID reuse or an explicit local override; never silently change shared defaults. `prefix` filters stored IDs, not labels. Recheck relevant values before a later write; changed token values need not change serialized preset references or page checksums. Stored inspection is not rendered-style verification.
- **Review a per-property handoff:** identify the token/preset binding, resolved value and intended shared role, or the literal value and reason for keeping it local (for example, source-specific responsive sizing). Reuse existing bindings on edits unless a change is scoped. Do not copy an audited preset's covered styles inline merely to make the page look branded; see [the override exceptions](#inline-tokens-as-fallback-not-duplication).
- **Describe propagation honestly:** a literal copied from a brand token is a snapshot, not a binding. A direct token reference can follow that token's value, but an inline override still masks the corresponding preset property, including a later change of token identity in that preset. Reusing a preset does not make every property or page automatically follow a rebrand. Rendering and VB preservation remain path/version-specific; keep unperformed checks pending.
- **Keep scope local:** page approval is not permission to create/update variables, presets or defaults, strip intentional overrides, normalize registries, or migrate other pages. Existing preset-required workflows retain their own required roles and refusal behavior; this convention adds no inline fallback or paid feature.

**Existing diviops.com / A0 pages stay inline-by-value.** Convert only named pages/properties for a separately approved token-consumption workflow or rebrand demo, with exact bindings, prior-content recovery and scoped render/VB checks. No bulk migration or new demo follows from this convention.

The guidance below applies once you've explicitly chosen the `oa` system on a site and audited its roles; these are role examples, not a requirement to rename or create tokens/presets:

**Use attribute-level presets (`groupPreset`) when:**
- Typography: heading sizes, body text sizes — reuse suitable audited `oa Heading H*` / `oa Text *` presets
- Button styling: use `oa Button *` presets via `groupPreset.button`
- Any style shared across 3+ modules

**Use inline `$variable()$` tokens when:**
- Colors on non-preset-covered attributes (backgrounds, borders)
- Spacing values
- Border radius

**Use hardcoded values when:**
- One-off values that don't fit the design system
- Content-specific styling (animation delays, specific positioning)
- You haven't bootstrapped the design system yet (this is the default for new sites — all patterns in design-guide.md work with hardcoded values)

### Optional Role Ownership: Cybersecurity CTA

**Stored-artifact analysis, not runtime proof.** The retained Cybersecurity Home example, "Accelerate Your Cybersecurity Strategy" with "Optimize Security", is native Section > Row > full-width Column > `divi/cta`. Its title, body and button are internal CTA slots, not standalone modules. Preserve that structure; standalone Heading/Text/Button module presets are not interchangeable with CTA styling.

An optional ownership convention separates four responsibilities: **variables** supply shared values; **option-group presets** reuse compatible property families; **module presets** coordinate styling for one module type; a **structural recipe** describes arrangement, content slots and spacing ownership. A recipe implies neither synchronized copies nor native Components support. Assign an intended owner per property and breakpoint/state, recording intentional local exceptions and which shared changes they mask.

`Heading / Section`, `Body / Standard` and `Button / Primary` can describe conceptual roles inside this CTA. They are optional aliases, not a catalog, rename instruction or three-preset mandate. Reuse existing suitable identities; extract families only where needed and slot-compatible. The retained section, row and CTA each bind a module preset; their definitions contain no option-group references.

- **Title/body:** the CTA preset stores title sizes `50px`/`32px`/`26px` for desktop/tablet/phone and line-height `1.3em`; body line-height is `1.8em`, without explicit body size/family in that branch. It also stores title `headingLevel: h2`. For adoption, choose document semantics independently of visual role; do not silently rewrite that source setting.
- **Button/colors:** the CTA preset stores primary-color binding, literal white text and `16px`/`40px` vertical/horizontal padding. Source inventory gives primary `#fe3c04` and section dark `#0c0c0c`; these are not destination-brand tokens or permission to map by label.
- **Container exceptions:** row preset padding is `60px`/`30px`/`20px` across breakpoints, but local desktop vertical padding is `8vw`, horizontal `60px`, with `20px` corners, primary border and artwork. CTA local transparent background, centered sizing, block display and `maxWidth: 900px` overlap a preset with empty background color and `maxWidth: none`. Retain pending intent/render checks; even equal horizontal padding is not safe-removal proof.
- **Instance content:** title, paragraph, button label and link stay local. The stored `#` destination is a placeholder requiring an agreed real destination.

Implicit defaults and effective inheritance remain unknown; absent group references or an unbound column do not prove their absence. Stored inactive/default settings are not cleanup candidates by themselves. No blind stripping: agree on preserve-versus-adopt intent and inspect exact destination identities using the [consumption guidance](#when-to-use-presets-vs-inline-styles) and [consolidation workflow](#consolidation-workflow). This analysis establishes no new runtime/VB acceptance, cross-site portability or general repair proof.

### Inline tokens as fallback, not duplication

When a module consumes a preset, **avoid duplicating values that the effective preset cascade already supplies.** A matching module-preset value alone is insufficient; an implicit group default may override it.

Inline `$variable()$` tokens are appropriate only when:
- **The preset doesn't cover that property** (e.g. preset sets background but you need a per-instance border color)
- **The renderer requires inline reinforcement** (e.g. image border-radius — the preset value alone doesn't render; see the Image entry in [module-formats.md Exceptions Quick Reference](module-formats.md#exceptions-quick-reference))
- **One-off override** for a specific instance that intentionally diverges from the preset
- **Required precedence exception** against a conflicting group/default value, even when the local value equals the module preset (see [Consolidation workflow](#consolidation-workflow)). Keep it explicitly instance-owned rather than claiming full preset control.

Why this matters: duplicating a preset's value inline doesn't break rendering, but it **fragments the source of truth**. A future preset edit (e.g. swapping `gcid-oa-neutral-950` for a new background token across the design system) won't propagate to instances that have inline overrides — you have to hunt them down in page markup. Prefer the preset as the source for properties it effectively controls, and report the exceptions above rather than stripping them blindly.

## Design System Manifest Schema

Each project stores a `.claude/design-system.json` file (NOT in the skill directory, NOT shipped to dist) that maps role keys to site-specific preset UUIDs. Generated by the bootstrap workflow in SKILL.md.

```json
{
  "$schema": "oa-design-system/v1",
  "project": "<project-name>",
  "bootstrapped": "<ISO-8601 timestamp>",
  "brand": {
    "primary":   { "name": "<color name>", "base": "<hex>" },
    "secondary": { "name": "<color name>", "base": "<hex>" },
    "neutral":   { "name": "<color name>", "base": "<hex>" }
  },
  "presets": {
    "<role-key>": { "id": "<divi-uuid>", "name": "oa <Preset Name>" }
  },
  "tokens": {
    "status": "none | partial | complete",
    "prefix": "oa",
    "counts": { "colors": 0, "numbers": 0 }
  }
}
```

**Role key convention**: lowercase preset name, drop `oa ` prefix, spaces to hyphens.
Example: `oa Heading H1 Small` → `heading-h1-small`
