# SaaS landing page

Use the customer's brief, existing brand and real product material. Start with
the problem a visitor needs to solve. Choose the next action and confirm its
destination. Use only the sections that help explain that decision.

## Section Structure

- **Opening.** State the outcome in one H1. Add supporting copy or a product
  view if it clarifies the promise. Keep one primary action clear. Offer a
  second route only when a distinct audience needs it.
- **Demonstration.** Show an actual workflow using a native Image and Text
  pair or a sequence of short steps. Preserve their reading order on phones.
- **Comparison.** If the brief asks for equal alternatives, use the
  [Group flex recipe](../design-guide.md#3-column-card-grid). For one
  important capability, give it space rather than manufacturing extra cards.
- **Evidence.** Use only approved material. Omit missing figures, testimonials,
  logos and ratings. Ask for supporting material when the brief requires it.
- **Next action.** Repeat the primary action only if it helps after a long
  explanation. Verify the destination and focus state.

## Animation pattern

Start static. For requested motion, use the [stagger recipe](../design-guide.md#animation-staggering)
selectively. Do not assume Divi automatically honors `prefers-reduced-motion`
for every module, custom animation, video or marquee. Check the rendered
result with the preference on and off in an authorized preview. Keep essential
content visible and controls usable. For custom CSS, start static and enable
movement only inside `@media (prefers-reduced-motion: no-preference)`.
Provide pause controls for continuous movement or keep it static.

## Native layout recipes

Use Section → Row → Column for the outer structure. In a requested split,
use a Group with `module.decoration.layout.desktop.value.flexDirection` set
to `row`, then `column` on phone. Let the content determine the widths.
For a requested code demonstration, a split can pair a monospace Text module
with a native benefit list. Two balanced child Groups can use `12_24` each
and `24_24` on phone. Preserve code whitespace and check long lines.

For a requested glass card, counter or gradient, see the
[design guide](../design-guide.md). Keep the site's approved palette and
use a Text paragraph for a genuinely useful category label.

## Using with presets

Use preset references only for audited shared roles under [the consumption convention](../presets.md#when-to-use-presets-vs-inline-styles); availability alone does not require them. Treat optional `.claude/design-system.json` mappings for `<role-key>` placeholders as discovery hints, then confirm the target site, exact preset identity, type/slot, styles and referenced token identities/current values before use. Keep reviewed page-local values where no suitable shared identity is trusted:

```jsonc
// Heading with preset — no inline size/weight/lineHeight needed
"groupPreset": {"designTitleText": {"presetId": ["<heading-h1>"], "groupName": "divi/font"}}

// Body text with preset
"groupPreset": {"designText": {"presetId": ["<text-standard>"], "groupName": "divi/font-body"}}
```

Override only the values that the brief changes. Check the finished page at
desktop and phone widths, including text wrapping, media and every real link.
