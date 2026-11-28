#!/usr/bin/env bash
# Lighthouse (mobile + desktop) median of N runs per URL.
#   bash scripts/lighthouse.sh [runs] [url...]
# Needs Node + Chrome. Results JSON in ./tasks/lighthouse/ (git-ignored).
set -u
RUNS="${1:-3}"; shift || true
URLS=("$@"); [ ${#URLS[@]} -eq 0 ] && URLS=("http://localhost:8080/" "http://localhost:8080/en/")
OUT="tasks/lighthouse"; mkdir -p "$OUT"
export CHROME_PATH="${CHROME_PATH:-C:/Program Files/Google/Chrome/Application/chrome.exe}"
for url in "${URLS[@]}"; do
  for ff in mobile desktop; do
    files=()
    for i in $(seq 1 "$RUNS"); do
      f="$OUT/$(echo "$url" | sed -E 's#https?://##; s#[^a-zA-Z0-9]+#_#g')-$ff-$i.json"
      preset=(); [ "$ff" = desktop ] && preset=(--preset=desktop) || preset=(--form-factor=mobile)
      npx -y lighthouse@12.8.2 "$url" --quiet "${preset[@]}" \
        --chrome-flags="--headless=new --blink-settings=preferredColorScheme=1" \
        --only-categories=performance,accessibility,best-practices,seo \
        --output=json --output-path="$f" >/dev/null 2>&1 && files+=("$f")
    done
    U="$url" FF="$ff" node -e '
      const files=process.argv.slice(2).map(f=>require(require("path").resolve(f)));
      if(!files.length){console.log("no results");process.exit(0)}
      const med=a=>{a=[...a].sort((x,y)=>x-y);return a[Math.floor(a.length/2)]};
      const c=k=>med(files.map(r=>Math.round((r.categories[k]?.score??0)*100)));
      const a=k=>med(files.map(r=>r.audits[k]?.numericValue ?? NaN));
      console.log(`${process.env.U} [${process.env.FF}] perf=${c("performance")} a11y=${c("accessibility")} bp=${c("best-practices")} seo=${c("seo")} | FCP ${(a("first-contentful-paint")/1000).toFixed(2)}s LCP ${(a("largest-contentful-paint")/1000).toFixed(2)}s TBT ${Math.round(a("total-blocking-time"))}ms CLS ${a("cumulative-layout-shift").toFixed(3)} SI ${(a("speed-index")/1000).toFixed(2)}s TTFB ${Math.round(a("server-response-time"))}ms`);
    ' "${files[@]}"
  done
done
