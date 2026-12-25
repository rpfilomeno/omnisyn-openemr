/**
 * Prints the walkthrough README to omnisyn-walkthrough.pdf (A4, images embedded, title "OmniSyn walkthrough") with
 * playwright-core and a Chromium. The Markdown subset the README uses (headings, paragraphs, nested lists, tables,
 * fenced code, images, inline code, bold, links) is rendered by the small converter below, so no Markdown library is
 * needed. Every image the README references must exist: a missing file stops the run with a non-zero exit code.
 * node make-pdf.mjs          renders README.md and writes omnisyn-walkthrough.pdf
 * node make-pdf.mjs --check  only verifies that every image referenced by the README exists (no browser, no write)
 * node make-pdf.mjs --verify only compares the PDF page count (pdfinfo) with the README note; exit 1 on mismatch
 * The README note prints its own page count, so a print is repeated (max 3) after the count in readme-text.json
 * (pdf.pages) and the README were updated, until the count is stable. Image paths must stay inside the walkthrough folder.
 * The only environment variable read is PLAYWRIGHT_CHROMIUM_PATH (a Chromium binary; default
 * ~/.cache/ms-playwright/chromium-1255/chrome-linux64/chrome). Nothing else is read, so no secret can be printed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
import { execFile } from 'node:child_process';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { promisify } from 'node:util';
import { homedir, tmpdir } from 'node:os';
import { dirname, join, relative, isAbsolute, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import process from 'node:process';

const HERE = dirname(fileURLToPath(import.meta.url));
const WALKTHROUGH = resolve(HERE, '..');
const README = join(WALKTHROUGH, 'README.md');
const PDF_FILE = join(WALKTHROUGH, 'omnisyn-walkthrough.pdf');
const TITLE = 'OmniSyn walkthrough';
const DEFAULT_CHROMIUM = join(homedir(), '.cache', 'ms-playwright', 'chromium-1255', 'chrome-linux64', 'chrome');

const IMAGE_PATTERN = /!\[([^\]]*)\]\(([^)\s]+)\)/g;

/** Every image path the README references, in order. */
export function referencedImages(markdown) {
    return [...markdown.matchAll(IMAGE_PATTERN)].map((m) => m[2]);
}

/** Paths of referenced images that are not files. */
export function missingImages(markdown, base = WALKTHROUGH) {
    return referencedImages(markdown).filter((p) => !existsSync(insideWalkthrough(base, p)));
}

const execFileAsync = promisify(execFile);
const README_TEXT = join(HERE, 'readme-text.json');

/** Resolves an image path and refuses anything outside the walkthrough folder. */
function insideWalkthrough(base, src) {
    const full = resolve(base, src);
    const rel = relative(WALKTHROUGH, full);
    if (rel === '' || rel.startsWith('..') || isAbsolute(rel)) {
        throw new Error(`make-pdf: image path escapes the walkthrough folder: ${src}`);
    }
    return full;
}

const escapeHtml = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function inline(text, base) {
    const codes = [];
    let out = text.replace(/`([^`]+)`/g, (_, c) => `\uE000${codes.push(`<code>${escapeHtml(c)}</code>`) - 1}\uE000`);
    out = out.replace(/<!--.*?-->/g, '');
    out = out.replace(/<(https?:\/\/[^>\s]+)>/g, (_, u) => `\uE001${escapeHtml(u)}\uE001`);
    out = escapeHtml(out);
    out = out.replace(/\uE001([^\uE001]+)\uE001/g, (_, u) => `<a href="${u}">${u}</a>`);
    out = out.replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, (_, alt, src) => `<span class="shot"><span class="shot-caption">${alt}</span><img alt="${alt}" src="${pathToFileURL(insideWalkthrough(base, src.replace(/&amp;/g, '&'))).href}"></span>`);
    out = out.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_, label, href) => `<a href="${href}">${label}</a>`);
    out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    return out.replace(/\uE000(\d+)\uE000/g, (_, i) => codes[Number(i)]);
}

const splitRow = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split(/(?<!\\)\|/).map((c) => c.trim().replace(/\\\|/g, '|'));
const isTableSep = (line) => /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)*\|?\s*$/.test(line ?? '');
const LIST_ITEM = /^(\s*)([-*]|\d+\.)\s+(.*)$/;

/** Converts the README Markdown to an HTML body. */
export function markdownToHtml(markdown, base = WALKTHROUGH) {
    const lines = markdown.replace(/<!--[\s\S]*?-->/g, '').split('\n');
    const html = [];
    let i = 0;
    while (i < lines.length) {
        const line = lines[i];
        if (line.trim() === '') { i++; continue; }
        const fence = line.match(/^(\s*)```/);
        if (fence) {
            const body = [];
            i++;
            while (i < lines.length && !/^\s*```/.test(lines[i])) body.push(lines[i++].replace(new RegExp(`^ {0,${fence[1].length}}`), ''));
            i++;
            html.push(`<pre><code>${escapeHtml(body.join('\n'))}</code></pre>`);
            continue;
        }
        // A line that is only an anchor (the step anchors of the README) stays a real anchor, so the in-page links work.
        const anchor = line.trim().match(/^<a id="([A-Za-z0-9_-]+)"><\/a>$/);
        if (anchor) {
            html.push(`<a id="${anchor[1]}"></a>`);
            i++;
            continue;
        }
        const heading = line.match(/^(#{1,6})\s+(.*)$/);
        if (heading) {
            html.push(`<h${heading[1].length}>${inline(heading[2], base)}</h${heading[1].length}>`);
            i++;
            continue;
        }
        if (line.trim().startsWith('|') && isTableSep(lines[i + 1])) {
            const head = splitRow(line);
            i += 2;
            const rows = [];
            while (i < lines.length && lines[i].trim().startsWith('|')) rows.push(splitRow(lines[i++]));
            html.push(`<table><thead><tr>${head.map((c) => `<th>${inline(c, base)}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${r.map((c) => `<td>${inline(c, base)}</td>`).join('')}</tr>`).join('')}</tbody></table>`);
            continue;
        }
        if (LIST_ITEM.test(line)) {
            const items = [];
            while (i < lines.length && lines[i].trim() !== '' && (LIST_ITEM.test(lines[i]) || /^\s+\S/.test(lines[i]))) {
                const m = lines[i].match(LIST_ITEM);
                if (m) items.push({ depth: Math.floor(m[1].length / 2), ordered: /\d/.test(m[2]), text: m[3] });
                else items[items.length - 1].text += ` ${lines[i].trim()}`;
                i++;
            }
            const stack = [];
            let out = '';
            for (const it of items) {
                const tag = it.ordered ? 'ol' : 'ul';
                while (stack.length > it.depth + 1) out += `</li></${stack.pop()}>`;
                if (stack.length === it.depth + 1) out += '</li>';
                else while (stack.length < it.depth + 1) { out += `<${tag}>`; stack.push(tag); }
                out += `<li>${inline(it.text, base)}`;
            }
            while (stack.length) out += `</li></${stack.pop()}>`;
            html.push(out);
            continue;
        }
        const para = [];
        while (i < lines.length && lines[i].trim() !== '' && !/^(#{1,6}\s|\s*```)/.test(lines[i]) && !LIST_ITEM.test(lines[i]) && !(lines[i].trim().startsWith('|') && isTableSep(lines[i + 1]))) para.push(lines[i++].trim());
        html.push(`<p>${inline(para.join(' '), base)}</p>`);
    }
    return html.join('\n');
}

const CSS = `
@page { size: A4; margin: 14mm 12mm; }
body { font-family: "DejaVu Sans", "Liberation Sans", Arial, sans-serif; font-size: 9.5pt; line-height: 1.4; color: #111; }
h1 { font-size: 18pt; } h2 { font-size: 14pt; border-bottom: 1px solid #999; padding-bottom: 2px; margin-top: 18pt; }
h3 { font-size: 11.5pt; margin-top: 14pt; } h4 { font-size: 10pt; }
h1, h2, h3, h4 { break-after: avoid; }
code { font-family: "DejaVu Sans Mono", monospace; font-size: 8.5pt; background: #f0f0f0; padding: 0 2px; overflow-wrap: anywhere; }
pre { background: #f5f5f5; border: 1px solid #ddd; padding: 6px; white-space: pre-wrap; overflow-wrap: anywhere; break-inside: avoid; }
pre code { background: none; padding: 0; }
table { border-collapse: collapse; width: 100%; margin: 6pt 0; table-layout: auto; font-size: 8.5pt; }
th, td { border: 1px solid #999; padding: 2px 4px; vertical-align: top; overflow-wrap: anywhere; }
th { background: #e8e8e8; } thead { display: table-header-group; } tr { break-inside: avoid; }
img { display: block; max-width: 100%; max-height: 120mm; width: auto; height: auto; border: 1px solid #bbb; margin: 4pt 0; break-inside: avoid; }
/* The input picture and the output picture of a step follow each other: a caption and a gap keep them apart. */
.shot { display: block; margin: 8pt 0 12pt; break-inside: avoid; }
.shot-caption { display: block; font-size: 8pt; color: #555; text-transform: capitalize; break-after: avoid; }
p, li { overflow-wrap: anywhere; } a { color: #0b4f9c; }
`;

/** Page count of a PDF from pdfinfo; stops loudly when pdfinfo is missing or prints no count. */
async function pdfPages(file) {
    let stdout;
    try {
        ({ stdout } = await execFileAsync('pdfinfo', [file]));
    } catch (e) {
        console.error(`make-pdf: pdfinfo (poppler-utils) is required and failed: ${e.code ?? e.message}`);
        process.exit(2);
    }
    const m = stdout.match(/^Pages:\s+(\d+)/m);
    if (!m) {
        console.error('make-pdf: pdfinfo printed no page count');
        process.exit(2);
    }
    return Number(m[1]);
}

const readNoteText = () => JSON.parse(readFileSync(README_TEXT, 'utf8'));

async function print(markdown, executablePath) {
    const { chromium } = await import('playwright-core');
    const dir = mkdtempSync(join(tmpdir(), 'omnisyn-pdf-'));
    const file = join(dir, 'walkthrough.html');
    writeFileSync(file, `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>${TITLE}</title><style>${CSS}</style></head><body>${markdownToHtml(markdown)}</body></html>`);
    const browser = await chromium.launch({ executablePath, args: ['--no-sandbox'] });
    try {
        const page = await browser.newPage();
        const failed = [];
        page.on('requestfailed', (r) => failed.push(r.url()));
        await page.goto(pathToFileURL(file).href, { waitUntil: 'load' });
        const broken = await page.evaluate(() => [...document.images].filter((im) => !im.complete || im.naturalWidth === 0).map((im) => im.src));
        if (broken.length > 0 || failed.length > 0) {
            console.error(`make-pdf: ${broken.length + failed.length} image(s) did not load:\n${[...broken, ...failed].map((u) => `  ${u}`).join('\n')}`);
            process.exit(1);
        }
        await page.pdf({ path: PDF_FILE, format: 'A4', printBackground: true, preferCSSPageSize: true, displayHeaderFooter: true, headerTemplate: '<span></span>', footerTemplate: '<div style="font-size:7pt;width:100%;text-align:center;"><span class="pageNumber"></span> / <span class="totalPages"></span></div>', margin: { top: '14mm', bottom: '16mm', left: '12mm', right: '12mm' } });
    } finally {
        await browser.close();
        rmSync(dir, { recursive: true, force: true });
    }
}

/** The numbers of PNG files on disk that the note quotes: step screenshots, dropdown screenshots and the start state screenshots. */
function pngCounts() {
    const count = (folder) => (existsSync(join(WALKTHROUGH, folder)) ? readdirSync(join(WALKTHROUGH, folder)).filter((f) => f.endsWith('.png')).length : 0);
    return { stepScreenshots: count('screenshots'), dropdownScreenshots: count('screenshots-dropdown'), startScreenshots: count('screenshots-start') };
}

async function main() {
    const markdown = readFileSync(README, 'utf8');
    const missing = missingImages(markdown);
    if (missing.length > 0) {
        console.error(`make-pdf: ${missing.length} image(s) referenced by README.md are missing:\n${missing.map((m) => `  ${m}`).join('\n')}`);
        process.exit(1);
    }
    const count = referencedImages(markdown).length;
    if (process.argv.includes('--check')) {
        console.log(`make-pdf --check: all ${count} images referenced by README.md exist`);
        return;
    }
    if (process.argv.includes('--verify')) {
        const actual = await pdfPages(PDF_FILE);
        const noted = readNoteText().pdf;
        if (actual !== noted.pages) {
            console.error(`make-pdf --verify: the PDF has ${actual} pages, the README note says ${noted.pages}`);
            process.exit(1);
        }
        const disk = pngCounts();
        if (disk.stepScreenshots !== noted.stepScreenshots || disk.dropdownScreenshots !== noted.dropdownScreenshots || disk.startScreenshots !== noted.startScreenshots) {
            console.error(`make-pdf --verify: the folders hold ${disk.stepScreenshots} step, ${disk.dropdownScreenshots} dropdown and ${disk.startScreenshots} start state screenshots, the recorded counts are ${noted.stepScreenshots}, ${noted.dropdownScreenshots} and ${noted.startScreenshots}`);
            process.exit(1);
        }
        console.log(`make-pdf --verify: ${actual} pages, matches the README note`);
        return;
    }
    const executablePath = process.env.PLAYWRIGHT_CHROMIUM_PATH || DEFAULT_CHROMIUM;
    if (!existsSync(executablePath)) {
        console.error(`make-pdf: no Chromium at ${executablePath}; set PLAYWRIGHT_CHROMIUM_PATH`);
        process.exit(2);
    }
    await execFileAsync('pdfinfo', ['-v']).catch(() => {
        console.error('make-pdf: pdfinfo (poppler-utils) is required and was not found');
        process.exit(2);
    });
    for (let attempt = 1; attempt <= 3; attempt++) {
        await print(readFileSync(README, 'utf8'), executablePath);
        const actual = await pdfPages(PDF_FILE);
        const text = readNoteText();
        const disk = pngCounts();
        const today = new Date().toISOString().slice(0, 10);
        if (text.pdf.printedOn === today && actual === text.pdf.pages && disk.stepScreenshots === text.pdf.stepScreenshots && disk.dropdownScreenshots === text.pdf.dropdownScreenshots && disk.startScreenshots === text.pdf.startScreenshots) {
            console.log(`make-pdf: wrote ${PDF_FILE} (${count} images embedded, ${actual} pages, stable after ${attempt} print(s))`);
            return;
        }
        console.log(`make-pdf: print ${attempt} has ${actual} pages, the README note says ${text.pdf.pages} (counts on disk: ${disk.stepScreenshots} step, ${disk.dropdownScreenshots} dropdown, ${disk.startScreenshots} start state); updating the note`);
        text.pdf.pages = actual;
        text.pdf.printedOn = today;
        // The counts are read from the folders on every print, never typed by hand.
        text.pdf.stepScreenshots = disk.stepScreenshots;
        text.pdf.dropdownScreenshots = disk.dropdownScreenshots;
        text.pdf.startScreenshots = disk.startScreenshots;
        writeFileSync(README_TEXT, `${JSON.stringify(text, null, 2)}\n`);
        await execFileAsync(process.execPath, [join(HERE, 'render-readme.mjs')], { cwd: HERE });
    }
    console.error('make-pdf: the page count did not stabilise in 3 prints');
    process.exit(1);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    await main();
}
