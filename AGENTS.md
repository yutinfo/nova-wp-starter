# Agent rules for this repo

- Read `docs/DESIGN.md` first. It is the contract (slugs, colors, meta keys, file names).
- Only edit the files your task sheet allows. Others are working on other folders in parallel; ignore errors from files outside your scope and report them.
- No PHP, Composer or WP-CLI on the host. Do not try to install them and do not use the network. The lead (Claude) lints and runs everything in Docker afterwards.
- PHP: `declare(strict_types=1);`, typed signatures, escape on output (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`), sanitize on input, nonces + capability checks on every form/action.
- No premium plugins, no external CDNs, no jQuery.
- Do not commit. Finish with: files changed, why, what you could not verify.
