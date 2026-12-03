# Snowe GO storefront

The customer shops by product, not campaign. Keep a playful sky-blue shell,
quiet white surfaces and pink prices. Use one primary decision per section;
do not turn the storefront into an operations dashboard.

## Theme

`apps/storefront/app/assets/css/tokens.css` owns palette, interaction colours,
type families, elevation, radii, spacing and motion. Use `--primary` for brand
accents and `--action` for buttons with white text. Use `--muted` for readable
small copy, not the lighter brand swatch. `--pink` is the price foreground;
`--accent` and `--blush` are decorative and background colours. Never rely
on colour alone. Statuses need a text label.

Fredoka is for headings, prices and buttons; Quicksand is for reading. Both
are served locally along with their licenses in `public/brand`. Reuse
`SnowIcon` (local Lucide sprite). Do not load runtime fonts or icons from a CDN.
Use the 4px spacing scale, `--radius-input` for fields, `--curve` for cards,
`--pill` for actions, and `--shadow` sparingly. Motion must respect reduced motion.

## Composition

| Job | Reuse |
| --- | --- |
| Site shell | `StoreHeader`, `StoreNavbar` (same links on mobile), `StoreSearchBar`, `StoreCategoryNavigation`, `PageContainer`, `StoreFooter` |
| Page title and section | `StoreHeading` with `section`, `title`, optional `description`; `.stack` and `.section-title` |
| Controls | `BaseButton` with explicit submit type, `BaseSearchInput`, `BaseQuantityStepper`, `BaseModal` (dialog or drawer), `BasePagination` |
| Forms | Native labelled input, select, textarea, checkbox and radio inherit theme styles. Preserve autocomplete, required/min/max, described errors and focus. Use native `details/summary` for disclosures. |
| Asynchronous view | `StoreResult` with status, empty slot and retry event. `BaseSkeleton` for initial loading, `BaseAlert` for failures, `StoreEmpty` for catalogue results. Background refresh must not unmount pending uploads. |
| Catalogue | `BannerCarousel`, `ProductGrid` / `StoreProductCard`, `FavoriteButton`. One product link per card; favorite is a separate real button. Use real campaign dates and origin. |
| Buying | `ProductShowcase`, `VariantPicker`, `PreOrderPeriodCard`, `AddToCart`, `ProductRecommendation`. Buying controls sit beside the gallery on desktop and below it on mobile. |
| Customer operations | `OrderStatusBadge`, `PriceBreakdown`, `AddressCard`, `AddressSelect`, `RequestOrderForm`, `CustomerLinks`, `RefundForm`, `PrivateEvidence` and `PrivateDownload` |

Nuxt auto-imports components. `.panel`, `.list-row`, `.actions`, `.filters`,
`.form-grid` and `.prose-copy` are shared layout primitives. `main.css` handles the
shell and page layouts, `atelier.css` the picker and page headings, `system.css`
the shared controls and responsive theme. Prefer these and native HTML before
adding wrappers or installing a library. Nuxt UI is used in admin; storefront
components must not assume its plugin exists.

## Data and interactions

- Show localized labels, meaningful order numbers and actual product names.
  Keep storage IDs, SKU lookup keys, payment integration details and enums out
  of customer copy. Unknown statuses get a neutral fallback, never a fabricated
  success. Keep the original values for API calls and state checks.
- Show price range before a SKU is selected, the selected unit price afterwards.
  Use offer availability, actual quota and order limits; don't label a per-order
  limit as total stock. A countdown describes time only; the API authorizes purchase.
- Keep RTS and PO together in Shop. Preserve the campaign-linked DP/full-payment
  options. Request Order remains private. Don't use navigation to imply payment
  has already happened.
- Recommendations use published products from the same category and exclude the
  current product. Hide the section if empty. Do not invent ratings, reviews,
  units sold, promotional vouchers, stock, chat operators or contact numbers.
  Only render a help shortcut when a published FAQ exists.
- Use a real link for navigation and a real button for an action. Keep active
  states, busy states, visible focus, useful empty messages and retry actions.
  Native modal dialogs support Escape and focus restoration. Use a manual banner
  carousel; a single banner needs no navigation.

## Acceptance checks

1. Test at 390px, 768px and 1280px. Check horizontal overflow, image fit,
   touch targets, sticky navigation and focus visibility.
2. Exercise keyboard search, category drawer, SKU switch, out-of-stock state,
   quantity limits and cart controls. Don't make a live payment for visual QA.
3. Verify loading, failure, empty result, retry and unknown route. Anonymous
   customers must still go through authentication for account operations.
4. Run `npm run lint`, `npm run typecheck`, `npm test` and `npm run build` in
   the storefront workspace. The test suite uses Vite SSR: register any new
   child components that the exercised page normally gets via Nuxt auto-imports.
