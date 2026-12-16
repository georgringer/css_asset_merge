# css_asset_merge

Merges external, local CSS files collected by TYPO3's `AssetCollector` into a few
concatenated files, to cut down the number of `<link>` tags produced by component
based frontends (e.g. one CSS file per Fluid component via vite-asset-collector).

It hooks into `BeforeStylesheetsRenderingEvent` and works on the collector state,
so it is **independent of vite** — any external stylesheet ends up here regardless
of who added it.

## What gets merged

A stylesheet is a merge candidate when **all** of the following hold:

- the source resolves to a **readable local `.css` file** (CDN/dev-server/`data:`
  URLs are left untouched);
- the file matches an explicit **group** pattern, or — with `directoryFallback` —
  shares a directory with its neighbours;
- it is **not** matched by an `exclude` pattern;
- its attributes (`media`, `rel`, `integrity`, …) are **identical** to the others
  it is merged with;
- the content has **no `@import`** and **no relative `url()`** (those would break
  when the file is relocated, so they are passed through instead of rewritten).

Two grouping modes decide *how* candidates are combined:

- **Explicit groups** (configured) are gathered across the whole document and
  merged into a **single file per group**, regardless of position — the merged
  file is inserted at the group's first member. This trades strict cascade order
  for maximal, page-independent (cacheable) merging, so only use it for
  **self-contained components** with no cross-component cascade dependencies.
  Groups are matched **first-wins**; use `priority` (higher = checked first) to
  control which group claims a file.
- **Directory fallback** stays positional: only a **contiguous run** of same
  directory + identical attributes is merged, preserving cascade order.

Duplicate sources are de-duplicated, and groups/runs smaller than `minFiles` are
left untouched.

The merged file is written to
`typo3temp/assets/css_asset_merge/<groupname>-<contenthash>.css` (the group name
is used as a readable prefix; the directory fallback has no name and is hash-only)
and only regenerated when a member changes.

## Activation

1. Include the site set in your site configuration (or as a dependency of your
   theme set):

   ```yaml
   dependencies:
       - georgringer/css-asset-merge
   ```

2. Enable it in the site settings (Settings module) or in
   `config/sites/<identifier>/settings.yaml`:

   ```yaml
   cssAssetMerge:
       enabled: true
       minFiles: 2
       directoryFallback: true
       groups:
           - name: critical
             priority: 100
             patterns:
                 - '/_assets/*/assets/index.css'
                 - '/_assets/*/assets/header.css'
                 - '/_assets/*/assets/footer.css'
           - name: theme
             patterns:
                 - '/_assets/*/assets/*.css'
       exclude:
           - '*/skip.css'
   ```

   A group may list several `patterns`; a stylesheet matching any of them joins
   that group. `pattern:` (a single string) is still accepted as a shorthand.
   `priority` (default `0`, higher = evaluated first) resolves which group claims
   a file when patterns overlap — above, `critical` is checked before the `theme`
   catch-all. The group `name` becomes the merged file's prefix.

Merging is opt-in and only active when `cssAssetMerge.enabled` is `true`.
