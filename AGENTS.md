# Storefront changes

Read `docs/UI-DESIGN-SYSTEM.md` before adding or modifying customer-facing UI.
Apply the storefront tokens and existing components, not admin UI styles. Keep the
API contracts, permissions, buying limits, payment choices and private-data
boundaries intact. Do not add nonfunctional actions or invented commerce metrics.

For visual changes, check keyboard focus, loading/empty/error states and mobile,
tablet and desktop layouts. Run the storefront lint, typecheck, tests and build.
Regenerate both contracts when changing any public API response.
