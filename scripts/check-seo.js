const fs = require('fs');
const path = require('path');
const assert = require('assert/strict');
// Usage: node scripts/check-seo.js <pages-dir> [assets-dir]
// pages-dir holds the rendered pages (php php/bin/render-all.php build/check); assets-dir holds css/js/img (docs).
const directory = path.resolve(process.argv[2] || 'build/check');
const assets = path.resolve(process.argv[3] || 'docs');
const config = require('../seo.config.json');
const base = (process.env.SITE_URL || config.siteUrl).replace(/\/$/, '');
const files = fs.readdirSync(directory).filter(f => f.endsWith('.html'));
const titles = new Set();
let images = 0;
for (const file of files) {
  const html = fs.readFileSync(path.join(directory, file), 'utf8');
  assert.equal((html.match(/<h1\b/g) || []).length, 1, `${file}: H1`);
  assert(!html.includes('@@'), `${file}: unresolved include`);
  assert(!html.includes('<x-slot'), `${file}: unfilled template slot`);
  assert(!/href="#"/.test(html), `${file}: link without target (href="#")`);
  assert(!/href="(?:\.\.\/|\.\/)*index\.html(?:[#?"])/.test(html), `${file}: internal link uses duplicate homepage URL`);
  assert(/<main id="main">/.test(html) && html.includes('href="#main"'), `${file}: skip link / main landmark`);
  const title = html.match(/<title>(.*?)<\/title>/s)?.[1];
  assert(title && !titles.has(title), `${file}: missing or duplicate title`);
  if (file === 'index.html') assert(title.startsWith(config.siteName), `${file}: title must start with the site name`);
  titles.add(title);
  const description = html.match(/<meta[^>]*name="description"[^>]*content="([^"]+)"/)?.[1];
  assert(description, `${file}: description`);
  const canonical = [...html.matchAll(/<link[^>]*rel="canonical"[^>]*href="([^"]+)"/g)];
  const url = `${base}/${file === 'index.html' ? '' : file}`;
  assert.equal(canonical.length, 1, `${file}: canonical count`);
  assert.equal(canonical[0][1], url, `${file}: canonical URL`);
  const ogTitle = html.match(/<meta[^>]*property="og:title"[^>]*content="([^"]+)"/)?.[1];
  const ogDescription = html.match(/<meta[^>]*property="og:description"[^>]*content="([^"]+)"/)?.[1];
  assert(ogTitle, `${file}: Open Graph title`);
  assert(ogDescription, `${file}: Open Graph description`);
  assert(html.includes(`property="og:url" content="${url}"`), `${file}: Open Graph URL`);
  assert(html.includes('property="og:locale" content="lv_LV"'), `${file}: Open Graph locale`);
  assert(html.includes(`property="og:site_name" content="${config.siteName}"`), `${file}: Open Graph site name`);
  assert(html.includes('name="twitter:card" content="summary"'), `${file}: Twitter card`);
  assert(html.includes(`name="twitter:title" content="${ogTitle}"`), `${file}: Twitter title`);
  assert(html.includes(`name="twitter:description" content="${ogDescription}"`), `${file}: Twitter description`);
  const ogImage = html.match(/<meta[^>]*property="og:image"[^>]*content="([^"]+)"/)?.[1];
  if (ogImage) assert(html.includes(`name="twitter:image" content="${ogImage}"`), `${file}: Twitter image`);
  const scripts = [...html.matchAll(/<script type="application\/ld\+json">([\s\S]*?)<\/script>/g)];
  assert.equal(scripts.length, 1, `${file}: JSON-LD count`);
  const graph = JSON.parse(scripts[0][1])['@graph'];
  const website = graph.find(g => g['@type'] === 'WebSite');
  assert.equal(website?.name, config.siteName, `${file}: WebSite name`);
  assert(website?.alternateName?.includes('Gehwol.lv'), `${file}: WebSite alternate name`);
  const webPage = graph.find(g => ['WebPage', 'CollectionPage'].includes(g['@type']));
  assert(webPage?.description, `${file}: WebPage description`);
  assert([...webPage.description].length <= 160, `${file}: description exceeds 160 characters`);
  if (/^(?:raksts|jaunums)-/.test(file)) {
    const article = graph.find(g => g['@type'] === 'Article');
    assert(article?.description && article?.datePublished && article?.dateModified, `${file}: Article structured data`);
    assert(html.includes(`property="article:published_time" content="${article.datePublished}"`), `${file}: article publication time`);
    assert(html.includes(`property="article:modified_time" content="${article.dateModified}"`), `${file}: article modification time`);
  }
  const breadcrumbs = graph.find(g => g['@type'] === 'BreadcrumbList');
  if (file !== 'index.html') {
    assert(breadcrumbs, `${file}: breadcrumbs`);
    const crumbs = breadcrumbs.itemListElement;
    assert.equal(crumbs[0].item, `${base}/`);
    assert.equal(crumbs.at(-1).item, url);
    crumbs.forEach((crumb, index) => {
      assert.equal(crumb.position, index + 1);
      assert(!crumb.name.includes(' / '), `${file}: breadcrumb contains multiple levels`);
      if (index > 0) assert.notEqual(crumb.item, `${base}/index.html`, `${file}: duplicate homepage breadcrumb`);
    });
  }
  for (const match of html.matchAll(/<img\b[^>]*>/g)) {
    images++;
    assert(/\balt="[^"]*"/.test(match[0]), `${file}: alt`);
    assert(/\bwidth="[1-9]\d*"/.test(match[0]) && /\bheight="[1-9]\d*"/.test(match[0]), `${file}: image dimensions`);
    assert(/\bloading="(?:lazy|eager)"/.test(match[0]), `${file}: image loading`);
  }
  for (const match of html.matchAll(/\b(?:href|src)="([^"]+)"/g)) {
    const relative = match[1].split('#')[0].split('?')[0];
    if (!relative || /^(?:[a-z]+:|\/\/)/i.test(relative)) continue;
    assert(fs.existsSync(path.resolve(directory, relative)) || fs.existsSync(path.resolve(assets, relative)), `${file}: broken reference ${relative}`);
  }
}
const sitemap = fs.readFileSync(path.join(directory, 'sitemap.xml'), 'utf8');
const locations = [...sitemap.matchAll(/<loc>([^<]+)<\/loc>/g)].map(m => m[1]);
assert.equal(new Set(locations).size, files.length, 'Sitemap unique URL count');
for (const file of files) assert(locations.includes(`${base}/${file === 'index.html' ? '' : file}`), `Missing sitemap URL: ${file}`);
assert(fs.readFileSync(path.join(directory, 'robots.txt'), 'utf8').includes(`Sitemap: ${base}/sitemap.xml`));
console.log(`SEO checks passed: ${files.length} pages, ${images} images, ${locations.length} sitemap URLs.`);
