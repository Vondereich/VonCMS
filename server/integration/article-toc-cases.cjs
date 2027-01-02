// Article markup and the contents box it must give. Run by `server/test-public-routing.cjs --toc`.
const h = (level, text, id) => `<h${level}${id ? ` id="${id}"` : ''}>${text}</h${level}>`;
const p = '<p>Ordinary text.</p>';
const link = (id, text) => `<li><a href="#${id}">${text}</a></li>`;

// The shape of a real generated article: a nav with seven numbered links, seven linked H2 and
// five H3 without an id. The wording is ours.
const turkish = [
  ['gece-uykusu-neden-onemli', 'Gece Uykusu Neden Önemli?'],
  ['hangi-saatte-yatmali', 'Hangi Saatte Yatmalı?'],
  ['odanin-isigi', 'Odanın Işığı'],
  ['cay-ve-kahve', 'Çay ve Kahve'],
  ['uyku-oncesi-aliskanliklar', 'Uyku Öncesi Alışkanlıklar'],
  ['sik-yapilan-hatalar', 'Sık Yapılan Hatalar'],
  ['sik-sorulan-sorular', 'Sık Sorulan Sorular'],
];
const turkishBody = (withIds) =>
  turkish.map(([id, text]) => h(2, text, withIds && id) + p).join('') +
  [
    'Kaç saat uyumalı?',
    'Öğle uykusu iyi mi?',
    'Telefon etkiler mi?',
    'Ne zaman doktora?',
    'Kaynaklar',
  ]
    .map((text) => h(3, text) + p)
    .join('');
const turkishList = `<ol>${turkish.map(([id, text], i) => link(id, `${i + 1}. ${text}`)).join('')}</ol>`;
const turkishNav = `<nav aria-label="İçindekiler"><strong>İçindekiler</strong>${turkishList}</nav>`;
const turkishIds = turkish.map(([id]) => id);
const a = (id, text) => `<a href="#${id}">${text}</a>`;
const abc = h(2, 'Alpha', 'a') + h(2, 'Beta', 'b') + h(2, 'Gamma', 'c');
const abcItems = ['2 a Alpha', '2 b Beta', '2 c Gamma'];
// Links to a few sections of a longer article. None of these replaces the contents box.
const eight = ['Alpha', 'Beta', 'Gamma', 'Delta', 'Zeta', 'Eta', 'Theta', 'Iota'];
const three = eight.slice(0, 3);
const eightBody = eight.map((text) => h(2, text, text.toLowerCase()) + p).join('');
const shortList = (tag = 'ul') =>
  `<${tag}>${three.map((text) => link(text.toLowerCase(), text)).join('')}</${tag}>`;
const partLists = {
  'a sentence with a colon': `<p>We compare two phones: ${a('alpha', 'Alpha')} and ${a('beta', 'Beta')}.</p>`,
  'see also': `<p>See also: ${a('alpha', 'Alpha')}, ${a('beta', 'Beta')}</p>`,
  'two jump links': `<p>${a('alpha', 'Jump to recipe')} | ${a('beta', 'Watch the video')}</p>`,
  'two jump links in two paragraphs': `<p>${a('alpha', 'Jump to recipe')}</p><p>${a('beta', 'Watch the video')}</p>`,
  'previous and next': eight
    .slice(1, 7)
    .map(
      (_, i) =>
        `<p>${a(eight[i].toLowerCase(), 'Previous')} | ${a(eight[i + 2].toLowerCase(), 'Next')}</p>`
    )
    .join(p),
  'a product table': `<table><tbody>${eight
    .slice(0, 3)
    .map((text) => `<tr><td>${text}</td><td>${a(text.toLowerCase(), 'Read review')}</td></tr>`)
    .join('')}</tbody></table>`,
  'a sentence about contents before a product list': `<p>The contents of the box were the same for all.</p><ul>${three
    .map((text) => link(text.toLowerCase(), `Our ${text} review`))
    .join('')}</ul>`,
  'the first titles without a label': shortList(),
  'other links below a contents label': `<p>Contents</p><p>See also: ${a('alpha', 'Alpha')}, ${a('beta', 'Beta')}</p>`,
  'text between a label and the links': `<p>Contents</p><p>We tested every phone for a week.</p>${shortList()}`,
  'a first item without a link and no label': shortList().replace('<ul>', '<ul><li>More</li>'),
  'two titles without a label': `<ul>${link('alpha', 'Alpha')}${link('beta', 'Beta')}</ul>`,
  'other words than the titles': `<ul>${link('alpha', 'Cheapest')}${link('beta', 'Fastest')}${link('gamma', 'Best')}</ul>`,
  takeaways: `<ul>${eight
    .slice(0, 3)
    .map((text) => `<li>${a(text.toLowerCase(), text)} is the best phone we tested</li>`)
    .join('')}</ul>`,
};
// A contents list that names only the first sections of a longer article is still the author's own.
const shortRow = three.map((text) => a(text.toLowerCase(), text)).join(' | ');
const shortLists = {
  'a label in a paragraph': `<p>Isi kandungan</p>${shortList()}`,
  'a bold label and numbers': `<p><strong>Table of Contents:</strong></p>${shortList('ol')}`,
  'a heading as label': `<h3>Daftar isi</h3>${shortList()}`,
  'a label in the same line': `<p>Contents: ${shortRow}</p>`,
  'a label and line breaks': `<p>Isi kandungan<br>${three.map((text) => a(text.toLowerCase(), text)).join('<br>')}</p>`,
  'a label outside a wrapper': `<p>In this article</p><div><div>${shortList()}</div></div>`,
  'a label as the last line of a paragraph': `<p>A long introduction to the subject.<br>Isi kandungan</p>${shortList()}`,
  'Turkish capitals and a symbol': `<p>📑 İÇİNDEKİLER</p>${shortList()}`,
  'a first item without a link': `<p>Isi kandungan</p>${shortList().replace('<ul>', '<ul><li>Pengenalan</li>')}`,
  'a label from a contents plugin': `<p>Contents [hide]</p>${shortList()}`,
  'capitals without accents': `<p>TABLE DES MATIERES</p>${shortList()}`,
  'a longer label': `<p>Isi Kandungan Artikel</p>${shortList()}`,
  'small headings below a label': `<p>Isi kandungan</p>${three.map((text) => `<h4>${a(text.toLowerCase(), text)}</h4>`).join('')}`,
  'a label and only two links': `<p>Isi kandungan</p><ul>${link('alpha', 'Alpha')}${link('beta', 'Beta')}</ul>`,
};
const withoutIds = (html) => html.replace(/(<h\d) id="[^"]*"/g, '$1');
// Ways in which authors write a contents list. None may get a second box.
const manualShapes = {
  'lines below a label': `<p><strong>Table of contents</strong><br>${a('a', 'Alpha')}<br>${a('b', 'Beta')}</p>`,
  'one line after a label': `<p><strong>Contents:</strong> ${a('a', 'Alpha')} | ${a('b', 'Beta')}</p>`,
  'a sentence with a colon': `<p>In this article: ${a('a', 'Alpha')}, ${a('b', 'Beta')} and ${a('c', 'Gamma')}</p>`,
  'steps outside the link': `<ul><li>Step 1: ${a('a', 'Alpha')}</li><li>Step 2: ${a('b', 'Beta')}</li></ul>`,
  'letters outside the link': `<ul><li>a) ${a('a', 'Alpha')}</li><li>ii. ${a('b', 'Beta')}</li></ul>`,
  'Chinese numbers outside the link': `<ul><li>一、${a('a', 'Alpha')}</li><li>二、${a('b', 'Beta')}</li></ul>`,
  'text after the link': `<ul><li>${a('a', 'Alpha')} (2 min)</li><li>${a('b', 'Beta')} – what you need before you start</li></ul>`,
  'a nested list': `<ul><li>${a('a', 'Alpha')}<ul><li>${a('b', 'Beta')}</li></ul></li></ul>`,
  'a table': `<table><tbody><tr><td>1</td><td>${a('a', 'Alpha')}</td></tr><tr><td>2</td><td>${a('b', 'Beta')}</td></tr></tbody></table>`,
  'a row after a label without a colon': `<p>Jump to ${a('a', 'Alpha')} | ${a('b', 'Beta')} | ${a('c', 'Gamma')}</p>`,
  'paragraphs with a description': `<p>${a('a', 'Alpha')} – what you need to know</p><p>${a('b', 'Beta')} – what it costs</p>`,
  'small headings': `<h4>${a('a', 'Alpha')}</h4><h4>${a('b', 'Beta')}</h4>`,
  'one paragraph each': `<p>${a('a', 'Alpha')}</p><p>${a('b', 'Beta')}</p>`,
  'addresses from before https and www': `<ul><li><a href="http://qa.test/blog/post#a">Alpha</a></li><li><a href="https://www.qa.test/blog/post#b">Beta</a></li></ul>`,
};

// Each case: the markup, the links the box must show, and the id of every heading afterwards.
module.exports = {
  p,
  h,
  turkishManual: p + turkishNav + turkishBody(true),
  turkishStripped: p + turkishList + turkishBody(false),
  cases: [
    { name: 'no heading', html: p, items: [], same: true },
    { name: 'two headings', html: h(2, 'A') + h(2, 'B'), items: [], same: true },
    {
      name: 'two H2 and one H3',
      html: h(2, 'First part') + h(3, 'Detail') + h(2, 'Second part'),
      items: [
        '2 toc-first-part First part',
        '3 toc-detail Detail',
        '2 toc-second-part Second part',
      ],
    },
    {
      name: 'an H3 before the first H2',
      html: h(3, 'Early') + h(2, 'Main') + h(3, 'Later'),
      items: ['3 toc-early Early', '2 toc-main Main', '3 toc-later Later'],
    },
    {
      name: 'H1, bold text and empty headings do not count',
      html:
        h(1, 'Title') +
        '<p><strong>Bold</strong></p>' +
        h(2, '') +
        h(2, '&nbsp;\u200b ') +
        h(3, '<img src="/a.png" alt="Picture">') +
        h(2, 'One') +
        h(2, 'Two'),
      items: [],
      same: true,
    },
    {
      name: 'a heading that is not shown does not count',
      html:
        h(2, 'One') +
        h(2, 'Two') +
        '<h2 style="display:none">Three</h2>' +
        `<div style="display: none">${h(2, 'Four')}</div>`,
      items: [],
      same: true,
    },
    {
      name: 'repeated titles get their own target',
      html: h(2, 'Summary') + h(2, 'Summary') + h(2, 'Summary 2') + h(3, 'Summary'),
      items: [
        '2 toc-summary Summary',
        '2 toc-summary-2 Summary',
        '2 toc-summary-2-2 Summary 2',
        '3 toc-summary-3 Summary',
      ],
    },
    {
      name: 'Unicode and punctuation',
      html: h(2, '大标题：介绍') + h(2, 'Привет, мир!') + h(2, '?!') + h(2, 'مقدمة في النوم'),
      items: [
        '2 toc-大标题-介绍 大标题：介绍',
        '2 toc-privet-mir Привет, мир!',
        '2 toc-section ?!',
        '2 toc-مقدمة-في-النوم مقدمة في النوم',
      ],
    },
    {
      name: 'valid ids stay; duplicate, spaced and taken ids are replaced',
      html:
        h(2, 'Kept', 'kept') +
        h(2, 'Copy', 'kept') +
        h(2, 'Spaced', 'a b') +
        '<p id="toc-plain">x</p>' +
        h(3, 'Plain'),
      items: ['2 kept Kept', '2 toc-copy Copy', '2 toc-spaced Spaced', '3 toc-plain-2 Plain'],
    },
    {
      name: 'an id used by the page itself moves, with the links to it',
      html:
        h(2, 'Find', 'digest-search') +
        h(2, 'B') +
        h(2, 'C') +
        '<p><a href="#digest-search">x</a></p>',
      reserved: ['digest-search'],
      items: ['2 toc-find Find', '2 toc-b B', '2 toc-c C'],
      includes: '<a href="#toc-find">',
    },
    {
      name: 'labels are plain text',
      html: h(2, 'A <em>B</em><br>C') + h(2, '&lt;img src=x onerror=alert(1)&gt;') + h(2, 'D'),
      items: [
        '2 toc-a-b-c A B C',
        '2 toc-img-src-x-onerror-alert-1 <img src=x onerror=alert(1)>',
        '2 toc-d D',
      ],
    },
    {
      name: 'a complete manual list stays alone',
      html: p + turkishNav + turkishBody(true),
      items: [],
      same: true,
    },
    {
      name: 'a manual list whose targets lost their ids works again',
      html: p + turkishList + turkishBody(false),
      items: [],
      ids: [...turkishIds, '', '', '', '', ''],
    },
    {
      name: 'a manual list with fewer than three headings is repaired too',
      html: `<ul>${link('a', 'Alpha')}${link('b', 'Beta')}</ul>` + h(2, 'Alpha') + h(2, 'Beta'),
      items: [],
      ids: ['a', 'b'],
    },
    {
      name: 'a repeated heading is not guessed',
      html:
        `<ul>${link('a', 'Alpha')}${link('b', 'Same')}${link('c', 'Gamma')}</ul>` +
        h(2, 'Alpha') +
        h(2, 'Same') +
        h(2, 'Same') +
        h(2, 'Gamma'),
      items: [],
      ids: ['a', '', '', 'c'],
    },
    {
      name: 'one id for two labels, and two ids for one heading, are not guessed',
      html:
        `<ul>${link('x', 'Alpha')}${link('x', 'Beta')}${link('c', 'Gamma')}${link('d', 'Gamma')}</ul>` +
        h(2, 'Alpha') +
        h(2, 'Beta') +
        h(2, 'Gamma'),
      items: [],
      same: true,
    },
    {
      name: 'an existing id is never replaced by a manual link',
      html:
        `<ul>${link('a', 'Alpha')}${link('b', 'Beta')}</ul>` + h(2, 'Alpha', 'own') + h(2, 'Beta'),
      items: [],
      ids: ['own', 'b'],
    },
    {
      name: 'an id that is used elsewhere or by the page is not restored',
      html:
        `<ul>${link('a', 'Alpha')}${link('root', 'Beta')}${link('a%20b', 'Gamma')}${link('%E0%A4%A', 'Delta')}</ul>` +
        '<p id="a">x</p>' +
        h(2, 'Alpha') +
        h(2, 'Beta') +
        h(2, 'Gamma') +
        h(2, 'Delta'),
      reserved: ['root'],
      items: [],
      same: true,
    },
    {
      name: 'targets inside or just before a heading, and encoded ids',
      html:
        `<ul>${link('one', 'x')}${link('two', 'y')}${link('ba%C5%9Fl%C4%B1k', 'z')}</ul>` +
        '<h2><span id="one"></span>One</h2><a id="two"></a><h2>Two</h2>' +
        h(2, 'Başlık', 'başlık'),
      items: [],
      same: true,
    },
    {
      name: 'full addresses of this page count, other pages do not',
      html:
        '<ul><li><a href="https://qa.test/blog/post/#a">A</a></li><li><a href="https://qa.test/blog/post#b">B</a></li></ul>' +
        h(2, 'A', 'a') +
        h(2, 'B', 'b') +
        h(2, 'C', 'c'),
      items: [],
      same: true,
    },
    {
      name: 'a list of links to other pages is not a contents list',
      html:
        '<ul><li><a href="https://qa.test/other#a">A</a></li><li><a href="https://qa.test/other#b">B</a></li></ul>' +
        h(2, 'A', 'a') +
        h(2, 'B', 'b') +
        h(2, 'C', 'c'),
      items: ['2 a A', '2 b B', '2 c C'],
      same: true,
    },
    {
      name: 'a hash link in a paragraph or inside a sentence is not a contents list',
      html:
        '<p>See <a href="#a">A</a> and <a href="#b">B</a>.</p><ul><li>Read <a href="#a">A</a> first</li><li>Then read <a href="#b">B</a></li></ul>' +
        h(2, 'A', 'a') +
        h(2, 'B', 'b') +
        h(2, 'C', 'c'),
      items: ['2 a A', '2 b B', '2 c C'],
      same: true,
    },
    ...Object.entries(manualShapes).map(([name, html]) => ({
      name: `manual list: ${name}`,
      html: p + html + abc,
      items: [],
      same: true,
    })),
    ...Object.entries(partLists).map(([name, html]) => ({
      name: `not a contents list: ${name}`,
      html: p + html + eightBody,
      items: eight.map((text) => `2 ${text.toLowerCase()} ${text}`),
      same: true,
    })),
    {
      name: 'not a contents list: titles below the article',
      html: eightBody + `<p>See also</p>${shortList()}`,
      items: eight.map((text) => `2 ${text.toLowerCase()} ${text}`),
      same: true,
    },
    ...Object.entries(shortLists).flatMap(([name, html]) => [
      { name: `short manual list: ${name}`, html: p + html + eightBody, items: [], same: true },
      {
        name: `short manual list without targets: ${name}`,
        html: p + html + withoutIds(eightBody),
        items: [],
        includes: '<h2 id="beta">Beta</h2>',
      },
    ]),
    ...[true, false].map((withIds) => ({
      name: `Codex: a labelled list of 3 of 7 titles, ${withIds ? 'with' : 'without'} ids`,
      html:
        `<p><strong>Isi kandungan</strong></p><ol>${link('alpha', 'Alpha')}${link('beta', 'Beta')}${link('gamma', 'Gamma')}</ol>` +
        ['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta', 'Eta']
          .map((text, i) => h(2, text, withIds && i < 3 && text.toLowerCase()) + p)
          .join(''),
      items: [],
      ids: ['alpha', 'beta', 'gamma', '', '', '', ''],
    })),
    {
      name: 'a label above two columns without targets',
      html:
        `<p>Isi kandungan</p><div><div>${shortList()}</div><div><ul>${link('delta', 'Delta')}${link('zeta', 'Zeta')}</ul></div></div>` +
        withoutIds(eightBody),
      items: [],
      includes: '<h2 id="zeta">Zeta</h2>',
    },
    {
      name: 'links in small headings without targets',
      html:
        eight.map((text) => `<h4>${a(text.toLowerCase(), text)}</h4>`).join('') +
        withoutIds(eightBody),
      items: [],
      includes: '<h2 id="beta">Beta</h2>',
    },
    {
      name: 'half of the items of a list is not most of them',
      html: `<ul><li>${a('a', 'Alpha')}</li><li>${a('b', 'Beta')}</li><li>More</li><li>Other</li></ul>${abc}`,
      items: abcItems,
      same: true,
    },
    {
      name: 'one label that starts with a number is not a numbered list',
      html:
        `<ul>${link('x', '1 bedroom flats')}${link('y', 'Studio flats')}${link('z', 'Houses')}</ul>` +
        h(2, 'Studio flats') +
        h(2, 'Bedroom flats') +
        h(2, 'Houses'),
      items: [],
      ids: ['y', '', 'z'],
    },
    {
      name: 'an anchor at the end of the paragraph before, and an id around a section',
      html:
        `<ul>${link('one', 'x')}${link('two', 'y')}</ul>` +
        '<p>Text.<a id="one"></a></p><h2>One</h2>' +
        `<div id="two"><h2>Two</h2>${p}</div>` +
        h(2, 'Three'),
      items: [],
      same: true,
    },
    {
      name: 'two jump links far apart are not a contents list',
      html: `<p>${a('a', 'Jump to alpha')}</p>${p}${abc}<p>${a('b', 'Back to beta')}</p>`,
      items: abcItems,
      same: true,
    },
    {
      name: 'a list that links to headings here and there is not a contents list',
      html: `<ul><li>One thing</li><li>${a('a', 'Alpha')}</li><li>Another</li><li>More</li><li>${a('b', 'Beta')}</li></ul>${abc}`,
      items: abcItems,
      same: true,
    },
    {
      name: 'a number that belongs to the title is not list numbering',
      html:
        `<ul>${link('x', '2025 prices')}${link('y', '5 tips')}${link('z', 'Opening hours')}${link('w', 'Contact')}</ul>` +
        h(2, 'Opening hours') +
        h(2, '2026 prices') +
        h(2, '7 tips') +
        h(2, 'Contact'),
      items: [],
      ids: ['z', '', '', 'w'],
    },
    {
      name: 'list numbers in several styles',
      html:
        `<ul>${link('a', '1 Alpha')}${link('b', '1.1 Beta')}${link('f', '2 Zeta')}${link('c', '三、Gamma')}${link('d', '4) Delta')}${link('e', 'Epsilon')}</ul>` +
        h(2, 'Alpha') +
        h(2, 'Beta') +
        h(2, 'Zeta') +
        h(2, 'Gamma') +
        h(2, '4.Delta') +
        h(2, '5. Epsilon'),
      items: [],
      ids: ['a', 'b', 'f', 'c', 'd', 'e'],
    },
    {
      name: 'a label with another number than its title is not guessed',
      html:
        `<ul>${link('a', '1. Alpha')}${link('b', '3. Beta')}${link('c', 'Gamma')}</ul>` +
        h(2, '1. Alpha') +
        h(2, '2. Beta') +
        h(2, 'Gamma'),
      items: [],
      ids: ['a', '', 'c'],
    },
    {
      name: 'Turkish capitals',
      html:
        `<ul>${link('a', 'İSTANBUL REHBERİ')}${link('b', 'KISA YOL')}</ul>` +
        h(2, 'İstanbul Rehberi') +
        h(2, 'Kısa Yol'),
      items: [],
      ids: ['a', 'b'],
    },
    {
      name: 'footnotes are not a contents list',
      html:
        '<p id="n1">x</p><p id="n2">y</p>' +
        h(2, 'A') +
        h(2, 'B') +
        h(2, 'C') +
        `<ol>${link('n1', '1')}${link('n2', '2')}</ol>`,
      items: ['2 toc-a A', '2 toc-b B', '2 toc-c C'],
    },
  ],
};
