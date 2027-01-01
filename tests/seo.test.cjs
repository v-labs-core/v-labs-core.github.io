const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { resolve } = require("node:path");
const { test } = require("node:test");

const origin = "https://vindem.tech";
const read = (path) => readFileSync(resolve(__dirname, "../docs", path), "utf8");
const home = read("index.html");
const privacy = read("privacy.html");

test("sitemap advertises only public canonical indexable pages", () => {
  const sitemap = read("sitemap.xml");
  assert.match(sitemap, /xmlns="http:\/\/www\.sitemaps\.org\/schemas\/sitemap\/0\.9"/);
  assert.deepEqual([...sitemap.matchAll(/<loc>([^<]+)<\/loc>/g)].map((m) => m[1]),
    [origin + "/", origin + "/privacy.html"]);
  assert.match(read("robots.txt"), /^User-agent: \*\nAllow: \/\n\nSitemap: https:\/\/vindem\.tech\/sitemap\.xml\n$/);
  for (const [html, url] of [[home, origin + "/"], [privacy, origin + "/privacy.html"]]) {
    const canonical = [...html.matchAll(/<link rel="canonical" href="([^"]+)"/g)];
    assert.equal(canonical.length, 1);
    assert.equal(canonical[0][1], url);
    assert.match(html, /name="robots" content="index, follow/);
  }
});

test("homepage share metadata uses a valid same-origin raster preview", () => {
  const preview = origin + "/assets/og-card.png";
  assert.ok(home.includes(`property="og:url" content="${origin}/"`));
  assert.ok(home.includes(`property="og:image" content="${preview}"`));
  assert.ok(home.includes(`name="twitter:image" content="${preview}"`));
  const png = readFileSync(resolve(__dirname, "../docs/assets/og-card.png"));
  assert.equal(png.subarray(0, 8).toString("hex"), "89504e470d0a1a0a");
  assert.equal(png.subarray(12, 16).toString(), "IHDR");
  assert.equal(png.readUInt32BE(16), 1200);
  assert.equal(png.readUInt32BE(20), 630);
});

test("structured data and navigation preserve the SMS privacy policy reference", () => {
  const schema = JSON.parse(home.match(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/)[1]);
  assert.equal(schema.url, origin + "/");
  assert.equal(schema.publisher.url, origin + "/");
  assert.equal(schema.publisher.logo, origin + "/assets/logo.png");
  const logo = readFileSync(resolve(__dirname, "../docs/assets/logo.png"));
  assert.equal(logo.subarray(0, 8).toString("hex"), "89504e470d0a1a0a");
  assert.equal(logo.readUInt32BE(16), 192);
  assert.equal(logo.readUInt32BE(20), 192);
  assert.equal(schema.hasPart.url, origin + "/privacy.html");
  assert.match(schema.hasPart.text, /does not share, sell, or rent your mobile phone number/);
  assert.match(privacy.replace(/\s+/g, " "), /does not share, sell, or rent your mobile phone number/);
  assert.match(home, /href="privacy\.html"/);
  assert.match(home, /window\.location\.hash === "#privacy-policy"[\s\S]*?window\.location\.replace\("privacy\.html"\)/);
});
