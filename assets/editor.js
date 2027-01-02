/* SEOKit Yoast-style real-time CJK+EN SEO, Readability & GEO editor engine (zero dependencies) */
(function () {
  'use strict';

  var TRANS_ZH = [
    '因此', '所以', '然而', '但是', '此外', '另外', '而且', '同时',
    '例如', '比如', '譬如', '换言之', '也就是说', '具体来说',
    '综上所述', '总之', '总结', '首先', '其次', '最后', '第一', '第二',
    '相比之下', '相反', '尽管', '虽然', '因为', '由于', '从而', '进而',
    '值得注意的是', '事实上', '实际上', '尤其是', '特别是'
  ];
  var TRANS_EN = [
    'however', 'therefore', 'moreover', 'furthermore', 'additionally',
    'for example', 'for instance', 'in contrast', 'consequently',
    'meanwhile', 'otherwise', 'specifically', 'finally', 'firstly',
    'secondly', 'because', 'although', 'instead', 'similarly'
  ];

  var NAMED_ENTITIES = {
    nbsp: ' ',
    ensp: ' ',
    emsp: ' ',
    thinsp: ' ',
    quot: '"',
    apos: "'",
    lt: '<',
    gt: '>',
    amp: '&',
    mdash: '\u2014',
    ndash: '\u2013',
    hellip: '\u2026',
    ldquo: '\u201C',
    rdquo: '\u201D',
    lsquo: '\u2018',
    rsquo: '\u2019',
    copy: '\u00A9',
    reg: '\u00AE',
    trade: '\u2122',
    times: '\u00D7',
    divide: '\u00F7',
    plusmn: '\u00B1',
    middot: '\u00B7',
    bull: '\u2022',
    laquo: '\u00AB',
    raquo: '\u00BB',
    larr: '\u2190',
    rarr: '\u2192',
    uarr: '\u2191',
    darr: '\u2193',
    euro: '\u20AC',
    pound: '\u00A3',
    yen: '\u00A5',
    cent: '\u00A2',
    sect: '\u00A7',
    para: '\u00B6',
    deg: '\u00B0',
    sup2: '\u00B2',
    sup3: '\u00B3',
    frac12: '\u00BD',
    frac14: '\u00BC',
    frac34: '\u00BE'
  };

  function decodeHtmlEntities(str) {
    // Single-pass decode matches PHP html_entity_decode() so &amp;#66; is never double-decoded.
    return String(str || '')
      .replace(/&(?:#(\d+)|#x([0-9a-f]+)|([a-z][a-z0-9]*));/gi, function (full, dec, hex, name) {
        if (dec !== undefined) {
          var cp = parseInt(dec, 10);
          if (cp === 160) return ' ';
          return cp > 0 && cp <= 0x10FFFF ? String.fromCodePoint(cp) : '';
        }
        if (hex !== undefined) {
          var hcp = parseInt(hex, 16);
          if (hcp === 160) return ' ';
          return hcp > 0 && hcp <= 0x10FFFF ? String.fromCodePoint(hcp) : '';
        }
        if (name !== undefined) {
          var low = name.toLowerCase();
          return Object.prototype.hasOwnProperty.call(NAMED_ENTITIES, low) ? NAMED_ENTITIES[low] : full;
        }
        return full;
      })
      .replace(/[\u00A0\u3000]/g, ' ');
  }

  function toPlain(raw) {
    var s = String(raw || '').replace(/^<!--markdown-->/, '');
    s = s.replace(/```[\s\S]*?```/g, ' ');
    s = s.replace(/~~~[\s\S]*?~~~/g, ' ');
    s = s.replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ');
    s = s.replace(/<!--[\s\S]*?-->/g, ' ');
    s = s.replace(/!\[([^\]]*)\]\([^)]*\)/g, ' $1 ');
    s = s.replace(/\[([^\]]+)\]\([^)]*\)/g, ' $1 ');
    s = s.replace(/`([^`]*)`/g, '$1');
    s = s.replace(/^[ \t]*#{1,6}[ \t]+/gm, '');
    s = s.replace(/^[ \t]*>[ \t]?/gm, '');
    s = s.replace(/^[ \t]*[-*+][ \t]+/gm, '');
    s = s.replace(/^[ \t]*\d+\.[ \t]+/gm, '');
    s = s.replace(/[*_~]{1,3}/g, '');
    s = s.replace(/<[^>]+>/g, ' ');
    s = decodeHtmlEntities(s);
    return s.replace(/\s+/g, ' ').trim();
  }

  function countUnits(plain) {
    if (!plain) return 0;
    var cjk = plain.match(/[\u4E00-\u9FFF\u3400-\u4DBF\u3040-\u30FF\uAC00-\uD7AF]/g);
    var without = plain.replace(/[\u4E00-\u9FFF\u3400-\u4DBF\u3040-\u30FF\uAC00-\uD7AF]/g, ' ');
    var words = without.match(/[A-Za-z0-9]+(?:['-][A-Za-z0-9]+)*/g);
    return (cjk ? cjk.length : 0) + (words ? words.length : 0);
  }

  function pixelWidth(text, isTitle) {
    var clean = String(text || '').replace(/\s+/g, ' ').trim();
    if (!clean) return 0;
    var scale = isTitle ? 1.0 : 0.72;
    var width = 0;
    for (var i = 0; i < clean.length; i++) {
      var cp = clean.codePointAt(i);
      if (cp > 0xFFFF) i++;
      var ch = clean[i];
      if (cp >= 0x2E80) width += 19.5;
      else if ('ilIjtf.,:;|!()[]\'` '.indexOf(ch) !== -1) width += 5.2;
      else if ('mMwWQGOD@%&'.indexOf(ch) !== -1) width += 14.5;
      else if (cp >= 65 && cp <= 90) width += 12.2;
      else if (cp >= 48 && cp <= 57) width += 10.6;
      else if (cp > 127) width += 11.5;
      else width += 9.8;
    }
    return Math.round(width * scale);
  }

  function escapeRegExp(s) {
    return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  }

  function resolveVars(tpl, titleVal, opts) {
    var o = opts || {};
    var sep = String(o.sep || '-').trim() || '-';
    var rawYear = String(o.currentYear || '').trim();
    var map = {
      '%%title%%': String(titleVal || '').trim(),
      '%%sitename%%': String(o.siteName || '').trim(),
      '%%sitedesc%%': String(o.siteDesc || '').trim(),
      '%%sep%%': sep,
      '%%category%%': '',
      '%%tag%%': '',
      '%%excerpt%%': '',
      '%%author%%': '',
      '%%page%%': '',
      '%%currentyear%%': rawYear || String(new Date().getUTCFullYear())
    };
    // Single-pass replacement matches PHP strtr() so literal tokens in title/sitename never double-expand.
    var out = String(tpl || '').replace(/%%[a-z]+%%/g, function (tok) {
      return Object.prototype.hasOwnProperty.call(map, tok) ? map[tok] : tok;
    });
    out = out.replace(/\s+/g, ' ').trim();
    // Collapse orphan separators identically to Service/TemplateVars.php.
    var qSep = escapeRegExp(sep);
    out = out.replace(new RegExp('(?:\\s*' + qSep + '\\s*){2,}', 'g'), function () { return ' ' + sep + ' '; });
    out = out.replace(new RegExp('^' + qSep + '\\s*'), '');
    out = out.replace(new RegExp('\\s*' + qSep + '\\s*$'), '');
    return out.replace(/\s+/g, ' ').trim();
  }

  function resolveEffectiveTitle(title, seoTitle, opts) {
    var o = opts || {};
    var defaultTpl = String(o.defaultTitleTemplate || '').trim();
    if (!defaultTpl && seoTitle.indexOf('%%') === -1) {
      return seoTitle || title;
    }
    var tpl = seoTitle || defaultTpl;
    return resolveVars(tpl, title, o);
  }

  function scoreChecks(checks) {
    if (!checks.length) return 0;
    var sum = 0;
    checks.forEach(function (c) {
      sum += c.status === 'good' ? 100 : (c.status === 'warn' ? 55 : 15);
    });
    return Math.round(sum / checks.length);
  }

  function extractImages(raw) {
    var alts = [];
    var s = String(raw || '');
    var reMd = /!\[([^\]]*)\]\([^)]+\)/g;
    var m;
    while ((m = reMd.exec(s)) !== null) {
      alts.push(String(m[1] || ''));
    }
    var reHtml = /<img\b([^>]*)>/gi;
    while ((m = reHtml.exec(s)) !== null) {
      var attrs = String(m[1] || '');
      var dm = attrs.match(/\balt\s*=\s*"([^"]*)"/i);
      if (dm) {
        alts.push(String(dm[1] || ''));
      } else {
        var sm = attrs.match(/\balt\s*=\s*'([^']*)'/i);
        alts.push(sm ? String(sm[1] || '') : '');
      }
    }
    return alts;
  }

  function countLinks(raw, siteUrl) {
    var urls = [];
    var m;
    // Avoid regex lookbehind (?<!!) so Safari < 16.4 parses editor.js cleanly, while still matching adjacent links.
    var reMd = /\[[^\]]+\]\(\s*([^)\s]+)[^)]*\)/g;
    while ((m = reMd.exec(raw)) !== null) {
      if (m.index > 0 && raw.charAt(m.index - 1) === '!') continue;
      urls.push(m[1]);
    }
    var reHtml = /<a\b[^>]*\bhref\s*=\s*["']([^"']+)["']/gi;
    while ((m = reHtml.exec(raw)) !== null) urls.push(m[1]);
    var siteHost = '';
    try { siteHost = siteUrl ? new URL(siteUrl).hostname.toLowerCase() : ''; } catch (e) {}
    var internal = 0, external = 0;
    urls.forEach(function (u) {
      u = String(u || '').trim();
      if (!u || u[0] === '#') return;
      if (u[0] === '/' && u[1] !== '/') { internal++; return; }
      try {
        var parseTarget = u.indexOf('//') === 0 ? 'https:' + u : u;
        var h = new URL(parseTarget).hostname.toLowerCase();
        if (!h) return;
        if (siteHost && h === siteHost) internal++;
        else external++;
      } catch (e) {}
    });
    return { internal: internal, external: external };
  }

  function analyzeInput(input) {
    var inp = input || {};
    var title = String(inp.title || '').trim();
    var seoTitleRaw = String(inp.seo_title || '').trim();
    var seoDescRaw = String(inp.seo_desc || '').trim();
    var slug = String(inp.slug || '').trim();
    var rawText = String(inp.text || '');
    var geoSummary = String(inp.geo_summary || '').trim();
    var geoTakeaways = String(inp.geo_takeaways || '').trim();
    var focusKw = String(inp.focus_kw || '').replace(/\s+/g, ' ').trim().toLowerCase();
    var isCorner = Number(inp.is_cornerstone || 0) === 1;
    var siteUrl = String(inp.site_url || '').replace(/\/$/, '');
    var kwConflicts = Number(inp.kw_conflicts || 0);
    var tplOpts = {
      defaultTitleTemplate: inp.default_title_template || '',
      siteName: inp.site_name || '',
      siteDesc: inp.site_desc || '',
      sep: inp.sep || '-',
      currentYear: inp.current_year || ''
    };

    var effectiveTitle = resolveEffectiveTitle(title, seoTitleRaw, tplOpts);
    var plain = toPlain(rawText);
    var plainLower = plain.toLowerCase();
    var units = countUnits(plain);
    var titlePx = pixelWidth(effectiveTitle, true);
    var descPx = pixelWidth(seoDescRaw, false);

    // SEO Checks (IDs & thresholds strictly aligned with Service/ContentAnalyzer.php)
    var seoChecks = [];
    if (!focusKw) seoChecks.push({ id: 'focus_kw', status: 'warn', label: '未设置焦点关键词', detail: '填写 1 个核心主题词以开启覆盖检查。' });
    else if (focusKw.length > 40) seoChecks.push({ id: 'focus_kw', status: 'warn', label: '焦点关键词偏长', detail: '建议精简至 2-12 个字。' });
    else seoChecks.push({ id: 'focus_kw', status: 'good', label: '已设置焦点关键词', detail: '当前：' + focusKw });

    if (focusKw) {
      seoChecks.push(kwConflicts > 0
        ? { id: 'kw_unique', status: 'bad', label: '存在关键词蚕食风险', detail: '站内已有 ' + kwConflicts + ' 篇其他公开内容使用相同焦点词。' }
        : { id: 'kw_unique', status: 'good', label: '焦点关键词站内唯一', detail: '未检测到相同焦点词冲突。' });
    }

    if (!effectiveTitle) seoChecks.push({ id: 'title_len', status: 'bad', label: '缺少 SEO 标题', detail: '请填写标题。' });
    else if (titlePx < 220) seoChecks.push({ id: 'title_len', status: 'warn', label: '标题宽度偏短', detail: '约 ' + titlePx + 'px（推荐 280-580px）。' });
    else if (titlePx > 600) seoChecks.push({ id: 'title_len', status: 'warn', label: '标题可能被截断', detail: '约 ' + titlePx + 'px（桌面端建议 ≤ 600px）。' });
    else seoChecks.push({ id: 'title_len', status: 'good', label: '标题宽度理想', detail: '约 ' + titlePx + 'px。' });

    if (focusKw) {
      var inT = effectiveTitle.toLowerCase().indexOf(focusKw) !== -1;
      seoChecks.push({ id: 'kw_title', status: inT ? 'good' : 'bad', label: inT ? 'SEO 标题包含焦点词' : 'SEO 标题缺少焦点词', detail: inT ? '相关性良好。' : '建议将焦点词放入标题前半部分。' });
    }

    if (!seoDescRaw) seoChecks.push({ id: 'desc_len', status: 'warn', label: '未填写 Meta 描述', detail: '留空将自动截取正文摘要。' });
    else if (descPx < 360) seoChecks.push({ id: 'desc_len', status: 'warn', label: 'Meta 描述偏短', detail: '约 ' + descPx + 'px（建议 520-920px）。' });
    else if (descPx > 960) seoChecks.push({ id: 'desc_len', status: 'warn', label: 'Meta 描述可能被截断', detail: '约 ' + descPx + 'px（建议 ≤ 960px）。' });
    else seoChecks.push({ id: 'desc_len', status: 'good', label: 'Meta 描述长度理想', detail: '约 ' + descPx + 'px。' });

    if (focusKw && seoDescRaw) {
      var inD = seoDescRaw.toLowerCase().indexOf(focusKw) !== -1;
      seoChecks.push({ id: 'kw_desc', status: inD ? 'good' : 'warn', label: inD ? 'Meta 描述包含焦点词' : 'Meta 描述不含焦点词', detail: inD ? '搜索结果可高亮匹配词。' : '建议在摘要中自然融入一次焦点词。' });
    }

    var minUnits = isCorner ? 800 : 350;
    if (units < 150) seoChecks.push({ id: 'word_count', status: 'bad', label: '正文内容过短（薄内容风险）', detail: '约 ' + units + ' 字/词。' });
    else if (units < minUnits) seoChecks.push({ id: 'word_count', status: 'warn', label: '正文偏短', detail: '约 ' + units + ' 字/词（建议 ≥ ' + minUnits + '）。' });
    else seoChecks.push({ id: 'word_count', status: 'good', label: '正文篇幅充足', detail: '约 ' + units + ' 字/词。' });

    if (focusKw) {
      var inIntro = plain.slice(0, 160).toLowerCase().indexOf(focusKw) !== -1;
      seoChecks.push({ id: 'kw_intro', status: inIntro ? 'good' : 'warn', label: inIntro ? '首段前部出现焦点词' : '首段未出现焦点词', detail: inIntro ? '开篇主题明确。' : '建议在前 150 字内自然提及。' });
      var hits = plainLower.split(focusKw).length - 1;
      var kwUnits = Math.max(1, countUnits(focusKw));
      var density = units > 0 ? ((hits * kwUnits) / units) * 100 : 0;
      if (hits === 0) seoChecks.push({ id: 'kw_density', status: 'bad', label: '正文未出现焦点词', detail: '出现 0 次。' });
      else if (density > 3.5) seoChecks.push({ id: 'kw_density', status: 'warn', label: '关键词密度偏高（警惕堆砌）', detail: '出现 ' + hits + ' 次（' + density.toFixed(2) + '%），建议适当使用同义表达。' });
      else if (density < 0.4 && !(units >= 600 && hits >= 2)) seoChecks.push({ id: 'kw_density', status: 'warn', label: '关键词出现偏少', detail: '出现 ' + hits + ' 次（' + density.toFixed(2) + '%），建议自然融入主题词。' });
      else seoChecks.push({ id: 'kw_density', status: 'good', label: '关键词分布自然', detail: '出现 ' + hits + ' 次（' + density.toFixed(2) + '%）。' });

      if (slug) {
        var hasUnderscoreOrLong = slug.indexOf('_') !== -1 || Array.from(slug).length > 80;
        var slugHit = slug.toLowerCase().indexOf(focusKw) !== -1;
        var kwHasCjk = /[\u4E00-\u9FFF\u3400-\u4DBF\u3040-\u30FF\uAC00-\uD7AF]/.test(focusKw);
        var isCleanAsciiSlug = Array.from(slug).length >= 3 && /^[a-z0-9]+(?:-[a-z0-9]+)*$/i.test(slug);
        if (hasUnderscoreOrLong) {
          seoChecks.push({ id: 'kw_slug', status: 'warn', label: 'URL 别名建议优化（优先使用连字符并控制长度）', detail: '当前别名：' + slug + '（Google 建议使用连字符“-”替代下划线“_”，且长度 ≤ 80）' });
        } else if (slugHit || (kwHasCjk && isCleanAsciiSlug)) {
          seoChecks.push({ id: 'kw_slug', status: 'good', label: slugHit ? 'URL 别名包含焦点词' : 'URL 别名规范（英文连字符语义别名）', detail: '当前别名：' + slug });
        } else {
          seoChecks.push({ id: 'kw_slug', status: 'warn', label: 'URL 别名不含焦点词（中文关键词可使用英文语义别名）', detail: '当前别名：' + slug });
        }
      }
    }

    var images = extractImages(rawText);
    if (images.length === 0) seoChecks.push({ id: 'img_alt', status: 'warn', label: '正文暂无配图', detail: '配图有助阅读体验与多模态收录。' });
    else {
      var emptyAlts = images.filter(function (a) { return String(a || '').trim() === ''; }).length;
      seoChecks.push(emptyAlts > 0
        ? { id: 'img_alt', status: 'warn', label: '部分图片缺少 Alt 文本', detail: emptyAlts + ' / ' + images.length + ' 张未填替代文本。' }
        : { id: 'img_alt', status: 'good', label: '所有图片均含 Alt 文本', detail: '共 ' + images.length + ' 张。' });
    }

    var lnk = countLinks(rawText, siteUrl);
    seoChecks.push({ id: 'internal_links', status: lnk.internal > 0 ? 'good' : 'warn', label: lnk.internal > 0 ? '包含站内链接' : '缺少站内链接', detail: '检测约 ' + lnk.internal + ' 条。' });
    seoChecks.push({ id: 'external_links', status: lnk.external > 0 ? 'good' : 'warn', label: lnk.external > 0 ? '包含外部权威引用' : '缺少外部来源引用', detail: '检测约 ' + lnk.external + ' 条。' });

    // Readability & GEO Checks
    var bodyNoCode = rawText.replace(/```[\s\S]*?```/g, '\n').replace(/^<!--markdown-->/, '');
    var readChecks = [];
    var hCount = (bodyNoCode.match(/^(?:[ \t]*#{2,4}[ \t]+\S|<h[2-4]\b[^>]*>)/gim) || []).length;
    if (units >= 350 && hCount === 0) readChecks.push({ id: 'subheadings', status: 'bad', label: '缺少二级/三级小标题', detail: '长文缺少 H2/H3 分层。' });
    else if (units >= 600 && units / Math.max(1, hCount) > 450) readChecks.push({ id: 'subheadings', status: 'warn', label: '小标题分布偏稀', detail: '共 ' + hCount + ' 个小标题。' });
    else readChecks.push({ id: 'subheadings', status: 'good', label: '标题层级结构清晰', detail: '检测到 ' + hCount + ' 个 H2-H4 小标题。' });

    var paras = bodyNoCode.split(/\r?\n\s*\r?\n/).map(function (b) { return b.trim(); }).filter(function (b) {
      return b && !/^(?:#{1,6}\s|>|\||[-*+]\s|\d+\.\s)/.test(b);
    }).map(toPlain).filter(function (p) { return countUnits(p) >= 5; });
    var longParas = paras.filter(function (p) { return countUnits(p) > 160; }).length;
    if (longParas > 0) readChecks.push({ id: 'para_len', status: 'warn', label: '存在过长段落', detail: longParas + ' 段超过 160 字/词。' });
    else if (paras.length > 0) readChecks.push({ id: 'para_len', status: 'good', label: '段落长度舒适', detail: '无压抑的长文字墙。' });

    var sents = plain.split(/[。！？!?]+|\.(?:\s+|$)/).map(function (s) { return s.trim(); }).filter(function (s) { return countUnits(s) >= 4; });
    var longSents = sents.filter(function (s) { return countUnits(s) > 55; }).length;
    var sRatio = sents.length ? (longSents / sents.length) * 100 : 0;
    if (sents.length >= 3 && sRatio > 25) readChecks.push({ id: 'sent_len', status: 'warn', label: '超长句比例偏高', detail: Math.round(sRatio) + '% 句子超过 55 字/词。' });
    else if (sents.length > 0) readChecks.push({ id: 'sent_len', status: 'good', label: '句子长短适中', detail: '长句占比 ' + Math.round(sRatio) + '%。' });

    var transHits = sents.filter(function (s) {
      for (var i = 0; i < TRANS_ZH.length; i++) if (s.indexOf(TRANS_ZH[i]) !== -1) return true;
      var lw = s.toLowerCase();
      for (var j = 0; j < TRANS_EN.length; j++) if (new RegExp('\\b' + TRANS_EN[j].replace(/\s+/g, '\\s+') + '\\b').test(lw)) return true;
      return false;
    }).length;
    var tRatio = sents.length ? (transHits / sents.length) * 100 : 0;
    if (sents.length >= 4 && tRatio < 15) readChecks.push({ id: 'transitions', status: 'warn', label: '逻辑过渡词偏少', detail: '仅约 ' + Math.round(tRatio) + '% 句子含衔接词。' });
    else if (sents.length >= 4) readChecks.push({ id: 'transitions', status: 'good', label: '逻辑连接自然', detail: '约 ' + Math.round(tRatio) + '% 句子含衔接词。' });

    var firstUnits = paras.length ? countUnits(paras[0]) : 0;
    readChecks.push(firstUnits >= 30 && firstUnits <= 170
      ? { id: 'geo_lead', status: 'good', label: 'GEO：开篇信息密度良好', detail: '首段适合作为 AI 搜索独立引用块。' }
      : { id: 'geo_lead', status: 'warn', label: 'GEO：建议优化首段直答', detail: '建议首段 40-150 字直接给出结论或定义。' });

    var hasStruct = /^(?:[ \t]*(?:[-*+]|\d+\.)[ \t]+\S|[ \t]*\|.+\|)/m.test(bodyNoCode) || /<(?:ul|ol|table)\b/i.test(bodyNoCode);
    readChecks.push({ id: 'geo_struct', status: hasStruct ? 'good' : 'warn', label: hasStruct ? 'GEO：包含列表或对比表格' : 'GEO：缺少列表或对比表格', detail: hasStruct ? '便于引擎提取结构化要点。' : '建议增加步骤列表或对比表格。' });

    var answerCuesZh = ['是指', '定义为', '核心结论', '总结来说', '简而言之', '一句话总结', '核心要点', '关键在于'];
    var hasAnswerSignal = geoSummary !== '' || geoTakeaways !== '';
    if (!hasAnswerSignal) {
      for (var ac = 0; ac < answerCuesZh.length; ac++) {
        if (plain.indexOf(answerCuesZh[ac]) !== -1) {
          hasAnswerSignal = true;
          break;
        }
      }
    }
    if (!hasAnswerSignal && /(?:^|[^a-zA-Z])(?:is defined as|in summary|key takeaways?|tl;dr|in short|to summarize)(?![a-zA-Z])/i.test(plain)) {
      hasAnswerSignal = true;
    }
    var hasDataSignal = /\d+(?:\.\d+)?\s*%/.test(plain)
      || /(?:^|[^a-zA-Z0-9])(?:\d+(?:\.\d+)?\s*(?:ms|kb|mb|gb|tb|px|qps|rps)(?![a-zA-Z])|v\d+\.\d+(?:\.\d+)?(?![a-zA-Z0-9]))/i.test(plain)
      || /\d+(?:\.\d+)?\s*(?:倍|篇|条|项|个|秒|毫秒|分钟|小时|天|年)/.test(plain);
    var hasSourceSignal = lnk.external > 0;
    var citSignals = (hasAnswerSignal ? 1 : 0) + (hasDataSignal ? 1 : 0) + (hasSourceSignal ? 1 : 0);
    if (citSignals >= 2) readChecks.push({ id: 'geo_citability', status: 'good', label: 'GEO：AI 可引用性信号充足（启发式）', detail: '具备多项结论、量化数据或来源信号。' });
    else if (citSignals === 1) readChecks.push({ id: 'geo_citability', status: 'warn', label: 'GEO：可补充摘要、量化数据或来源引用（启发式）', detail: '当前仅满足 1 项启发式信号（不承诺 AI 引用率或排名提升）。' });
    else if (units >= 350) readChecks.push({ id: 'geo_citability', status: 'bad', label: 'GEO：长文缺少摘要结论、量化数据与来源（启发式）', detail: '建议补充 TL;DR 摘要、核心要点、真实数据或权威来源链接。' });
    else readChecks.push({ id: 'geo_citability', status: 'warn', label: 'GEO：建议补充一句话摘要或量化事实（启发式）', detail: '启发式分析：补充明确结论与一手出处有助于信息抽取。' });

    return {
      effectiveTitle: effectiveTitle,
      plain: plain,
      wordCount: units,
      titlePx: titlePx,
      descPx: pixelWidth(seoDescRaw, false),
      seoScore: scoreChecks(seoChecks),
      readabilityScore: scoreChecks(readChecks),
      seoChecks: seoChecks,
      readabilityChecks: readChecks
    };
  }

  if (typeof document === 'undefined') {
    var rootScope = typeof globalThis !== 'undefined' ? globalThis : null;
    if (rootScope) {
      rootScope.__SEOKIT_ANALYZE__ = analyzeInput;
    }
    return;
  }
  var box = document.getElementById('seokit-metabox');
  if (!box) return;

  var cfg = {};
  try {
    cfg = JSON.parse(box.getAttribute('data-seokit-config') || '{}');
  } catch (e) {
    cfg = {};
  }

  var elTitle = document.getElementById('title');
  var elText = document.getElementById('text');
  var elSlug = document.getElementById('slug');
  var elFocus = document.getElementById('seokit-focus-kw');
  var elSeoTitle = document.getElementById('seokit-seo-title');
  var elSeoDesc = document.getElementById('seokit-seo-desc');
  var elGeoSummary = document.getElementById('seokit-geo-summary');
  var elGeoTakeaways = document.getElementById('seokit-geo-takeaways');
  var elOgTitle = document.getElementById('seokit-og-title');
  var elOgDesc = document.getElementById('seokit-og-desc');
  var elOgImg = document.getElementById('seokit-og-image');
  var elCanonical = document.getElementById('seokit-canonical');
  var elSitemapExclude = document.getElementById('seokit-sitemap-exclude');
  var elCornerHidden = document.getElementById('seokit-cornerstone');
  var elCornerSide = document.getElementById('seokit-side-cornerstone');
  var elSerpPreview = document.getElementById('seokit-serp-preview');
  var elKwConflict = document.getElementById('seokit-kw-conflict');
  var kwConflictCount = 0;

  function dotBucket(score) {
    if (score >= 75) return 'good';
    if (score >= 45) return 'warn';
    return 'bad';
  }

  function renderCheckList(container, checks) {
    if (!container) return;
    while (container.firstChild) container.removeChild(container.firstChild);
    var groups = [
      { key: 'bad', title: '问题（优先修复）' },
      { key: 'warn', title: '待改进' },
      { key: 'good', title: '表现良好' }
    ];
    groups.forEach(function (g) {
      var items = checks.filter(function (c) { return c.status === g.key; });
      if (!items.length) return;
      var gt = document.createElement('div');
      gt.className = 'seokit-check-group-title';
      gt.textContent = g.title + '（' + items.length + '）';
      container.appendChild(gt);
      items.forEach(function (item) {
        var row = document.createElement('div');
        row.className = 'seokit-check-item';
        var dot = document.createElement('span');
        dot.className = 'seokit-dot seokit-dot-' + item.status;
        var text = document.createElement('div');
        var strong = document.createElement('strong');
        strong.textContent = item.label;
        var detail = document.createElement('span');
        detail.className = 'seokit-check-detail';
        detail.textContent = item.detail;
        text.appendChild(strong);
        text.appendChild(detail);
        row.appendChild(dot);
        row.appendChild(text);
        container.appendChild(row);
      });
    });
  }

  function setMeter(fillEl, px, goodMin, maxPx) {
    if (!fillEl) return;
    var pct = Math.min(100, Math.round((px / maxPx) * 100));
    fillEl.style.width = pct + '%';
    if (px === 0) fillEl.style.backgroundColor = '#94a3b8';
    else if (px > maxPx) fillEl.style.backgroundColor = '#dc2626';
    else if (px >= goodMin) fillEl.style.backgroundColor = '#16a34a';
    else fillEl.style.backgroundColor = '#d97706';
  }

  function renderHighlightedDesc(el, text, kw) {
    while (el.firstChild) el.removeChild(el.firstChild);
    if (!text) return;
    if (!kw) {
      el.textContent = text;
      return;
    }
    var lower = text.toLowerCase();
    var idx = lower.indexOf(kw);
    if (idx === -1) {
      el.textContent = text;
      return;
    }
    if (idx > 0) el.appendChild(document.createTextNode(text.slice(0, idx)));
    var mark = document.createElement('mark');
    mark.textContent = text.slice(idx, idx + kw.length);
    el.appendChild(mark);
    if (idx + kw.length < text.length) el.appendChild(document.createTextNode(text.slice(idx + kw.length)));
  }

  function extractFirstImg(raw) {
    var m = String(raw || '').match(/!\[[^\]]*\]\(\s*([^)\s]+)/);
    if (m && m[1] && /^https?:\/\//i.test(m[1])) return m[1];
    if (m && m[1] && /^\/(?!\/)/.test(m[1])) return m[1];
    var h = String(raw || '').match(/<img\b[^>]*\bsrc\s*=\s*["']([^"']+)["']/i);
    if (h && h[1] && (/^https?:\/\//i.test(h[1]) || /^\/(?!\/)/.test(h[1]))) return h[1];
    return '';
  }

  function runAnalysis() {
    var rawPostTitle = elTitle ? elTitle.value.trim() : '';
    var rawText = elText ? elText.value : '';
    var slug = elSlug ? elSlug.value.trim() : '';
    var focusKw = elFocus ? elFocus.value.replace(/\s+/g, ' ').trim().toLowerCase() : '';
    var seoTitleRaw = elSeoTitle ? elSeoTitle.value.trim() : '';
    var seoDescRaw = elSeoDesc ? elSeoDesc.value.trim() : '';

    var result = analyzeInput({
      title: rawPostTitle,
      seo_title: seoTitleRaw,
      seo_desc: seoDescRaw,
      slug: slug,
      text: rawText,
      geo_summary: elGeoSummary ? elGeoSummary.value : '',
      geo_takeaways: elGeoTakeaways ? elGeoTakeaways.value : '',
      focus_kw: focusKw,
      is_cornerstone: elCornerHidden && elCornerHidden.value === '1' ? 1 : 0,
      site_url: cfg.siteUrl || '',
      kw_conflicts: kwConflictCount,
      default_title_template: cfg.defaultTitleTemplate || '%%title%% %%sep%% %%sitename%%',
      site_name: cfg.siteName || '',
      site_desc: cfg.siteDesc || '',
      sep: cfg.sep || '-'
    });

    var effectiveTitle = result.effectiveTitle;
    var plain = result.plain;
    var autoExcerpt = plain.length > 155 ? plain.slice(0, 154) + '…' : plain;
    var effectiveDesc = seoDescRaw || autoExcerpt || (cfg.siteDesc || '');
    var titlePx = result.titlePx;
    var descPx = pixelWidth(seoDescRaw || autoExcerpt, false);
    var titlePxEl = document.getElementById('seokit-title-px');
    var descPxEl = document.getElementById('seokit-desc-px');
    if (titlePxEl) titlePxEl.textContent = titlePx + 'px / 600px';
    if (descPxEl) descPxEl.textContent = descPx + 'px / 960px';
    setMeter(document.getElementById('seokit-title-meter'), titlePx, 280, 600);
    setMeter(document.getElementById('seokit-desc-meter'), descPx, 520, 960);

    // SERP Preview
    var serpUrl = (cfg.siteUrl || 'https://example.com').replace(/\/$/, '') + (slug ? '/' + slug : '');
    var elSerpUrl = document.getElementById('seokit-serp-url');
    var elSerpTitle = document.getElementById('seokit-serp-title');
    var elSerpDesc = document.getElementById('seokit-serp-desc');
    if (elSerpUrl) elSerpUrl.textContent = serpUrl;
    if (elSerpTitle) elSerpTitle.textContent = effectiveTitle || '在此输入文章标题';
    if (elSerpDesc) renderHighlightedDesc(elSerpDesc, effectiveDesc.slice(0, 160), focusKw);

    // Social Preview
    var ogTitlePrev = document.getElementById('seokit-og-title-preview');
    var ogDescPrev = document.getElementById('seokit-og-desc-preview');
    var ogImgEl = document.getElementById('seokit-og-img-preview');
    var ogEmptyEl = document.getElementById('seokit-og-img-empty');
    if (ogTitlePrev) ogTitlePrev.textContent = (elOgTitle && elOgTitle.value.trim()) || effectiveTitle || rawPostTitle || '文章标题预览';
    if (ogDescPrev) ogDescPrev.textContent = (elOgDesc && elOgDesc.value.trim()) || effectiveDesc || '文章摘要预览';
    var imgCandidate = (elOgImg && elOgImg.value.trim()) || extractFirstImg(rawText) || (cfg.defaultOgImage || '');
    if (ogImgEl && ogEmptyEl) {
      if (imgCandidate && (/^https?:\/\//i.test(imgCandidate) || /^\/(?!\/)/.test(imgCandidate))) {
        ogImgEl.src = imgCandidate;
        ogImgEl.hidden = false;
        ogEmptyEl.hidden = true;
      } else {
        ogImgEl.hidden = true;
        ogEmptyEl.hidden = false;
      }
    }

    updateScoreUI('seo', result.seoScore);
    updateScoreUI('read', result.readabilityScore);
    renderCheckList(document.getElementById('seokit-seo-checks'), result.seoChecks);
    renderCheckList(document.getElementById('seokit-read-checks'), result.readabilityChecks);
  }

  function updateScoreUI(kind, score) {
    var b = dotBucket(score);
    ['top', 'side'].forEach(function (pos) {
      var dot = document.getElementById('seokit-' + pos + '-' + kind + '-dot');
      var num = document.getElementById('seokit-' + pos + '-' + kind + '-score');
      if (dot) dot.className = 'seokit-dot seokit-dot-' + b;
      if (num) num.textContent = String(score);
    });
  }

  // Tab switching
  var linksLoaded = false;
  function activateTab(tabName) {
    box.querySelectorAll('.seokit-tab').forEach(function (t) {
      var active = t.getAttribute('data-seokit-tab') === tabName;
      t.classList.toggle('is-active', active);
      t.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    box.querySelectorAll('.seokit-panel').forEach(function (p) {
      p.hidden = p.getAttribute('data-seokit-panel') !== tabName;
      p.classList.toggle('is-active', !p.hidden);
    });
    if (tabName === 'links' && !linksLoaded) {
      loadLinkAssistant();
    }
  }

  box.querySelectorAll('.seokit-tab').forEach(function (t) {
    t.addEventListener('click', function () {
      activateTab(t.getAttribute('data-seokit-tab'));
    });
  });

  // Sidebar jump buttons
  document.querySelectorAll('[data-seokit-jump]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      activateTab(btn.getAttribute('data-seokit-jump'));
      box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  });

  // Device toggle
  box.querySelectorAll('.seokit-device-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var dev = btn.getAttribute('data-seokit-device');
      box.querySelectorAll('.seokit-device-btn').forEach(function (b) { b.classList.toggle('is-active', b === btn); });
      if (elSerpPreview) {
        elSerpPreview.classList.toggle('is-mobile', dev === 'mobile');
        elSerpPreview.classList.toggle('is-desktop', dev !== 'mobile');
      }
    });
  });

  // Variable pills insertion
  box.querySelectorAll('.seokit-var-pill').forEach(function (pill) {
    pill.addEventListener('click', function () {
      var token = pill.getAttribute('data-token') || '';
      var targetId = pill.parentNode.getAttribute('data-target');
      var target = document.getElementById(targetId);
      if (!target) return;
      var start = typeof target.selectionStart === 'number' ? target.selectionStart : target.value.length;
      var end = typeof target.selectionEnd === 'number' ? target.selectionEnd : start;
      target.value = target.value.slice(0, start) + ' ' + token + ' ' + target.value.slice(end);
      target.value = target.value.replace(/\s+/g, ' ').trim();
      target.focus();
      runAnalysis();
    });
  });

  // Attachment thumbnail picker
  box.querySelectorAll('.seokit-att-thumb').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (elOgImg) {
        elOgImg.value = btn.getAttribute('data-url') || '';
        runAnalysis();
      }
    });
  });

  // Cornerstone sidebar sync
  if (elCornerSide && elCornerHidden) {
    elCornerSide.addEventListener('change', function () {
      elCornerHidden.value = elCornerSide.checked ? '1' : '0';
      runAnalysis();
    });
  }

  // Bidirectional sync with #custom-field shared contract (canonical & sitemap_exclude)
  var syncNote = document.getElementById('seokit-sync-note');
  function bindSharedField(fieldName, targetInput, isRadio) {
    var selector = 'input[name="fields[' + fieldName + ']"]';
    var nodes = document.querySelectorAll(selector);
    if (!nodes.length || !targetInput) return;
    if (syncNote) syncNote.hidden = false;

    var hasRadio = false;
    nodes.forEach(function (n) {
      if (n.type && n.type.toLowerCase() === 'radio') hasRadio = true;
    });

    if (isRadio && hasRadio) {
      nodes.forEach(function (radio) {
        radio.addEventListener('change', function () {
          if (radio.checked) targetInput.value = radio.value;
        });
      });
      targetInput.addEventListener('change', function () {
        nodes.forEach(function (radio) { radio.checked = (radio.value === targetInput.value); });
      });
    } else {
      var fieldInput = nodes[0];
      fieldInput.addEventListener('input', function () {
        targetInput.value = fieldInput.value;
      });
      targetInput.addEventListener('input', function () {
        fieldInput.value = targetInput.value;
      });
      targetInput.addEventListener('change', function () {
        fieldInput.value = targetInput.value;
      });
    }
  }
  bindSharedField('canonical', elCanonical, false);
  bindSharedField('sitemap_exclude', elSitemapExclude, true);

  // Debounced input listeners
  var timer = null;
  function schedule() {
    if (timer) clearTimeout(timer);
    timer = setTimeout(runAnalysis, 180);
  }
  [elTitle, elText, elSlug, elFocus, elSeoTitle, elSeoDesc, elGeoSummary, elGeoTakeaways, elOgTitle, elOgDesc, elOgImg].forEach(function (el) {
    if (el) {
      el.addEventListener('input', schedule);
      el.addEventListener('change', schedule);
    }
  });

  // Live focus keyword cannibalization check
  function checkCannibalization() {
    if (!elFocus || !cfg.cannibalizationUrl) return;
    var kw = elFocus.value.trim();
    if (!kw) {
      kwConflictCount = 0;
      if (elKwConflict) elKwConflict.hidden = true;
      runAnalysis();
      return;
    }
    var fd = new FormData();
    fd.append('focus_kw', kw);
    fd.append('cid', String(cfg.cid || 0));
    fetch(cfg.cannibalizationUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        var conflicts = (res && res.ok && Array.isArray(res.conflicts)) ? res.conflicts : [];
        kwConflictCount = conflicts.length;
        if (elKwConflict) {
          if (conflicts.length > 0) {
            elKwConflict.textContent = '⚠ 焦点词重复提示：已有文章使用此关键词（' + conflicts.map(function (c) { return c.title; }).join('、') + '）。';
            elKwConflict.hidden = false;
          } else {
            elKwConflict.hidden = true;
          }
        }
        runAnalysis();
      })
      .catch(function () {});
  }
  if (elFocus && cfg.cannibalizationUrl) {
    elFocus.addEventListener('blur', checkCannibalization);
  }

  // Optional backend-proxied AI Title/Description draft button
  var aiBtn = document.getElementById('seokit-ai-draft-btn');
  var aiStatus = document.getElementById('seokit-ai-status');
  if (aiBtn && cfg.aiDraftUrl) {
    aiBtn.addEventListener('click', function () {
      aiBtn.disabled = true;
      if (aiStatus) aiStatus.textContent = '正在请求管理员配置的 AI 服务生成草案…';
      var fd = new FormData();
      fd.append('cid', String(cfg.cid || 0));
      fd.append('title', elTitle ? elTitle.value : '');
      fd.append('text', elText ? elText.value.slice(0, 1500) : '');
      fd.append('focus_kw', elFocus ? elFocus.value : '');
      fetch(cfg.aiDraftUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.ok) {
            if (res.seo_title && elSeoTitle) elSeoTitle.value = res.seo_title;
            if (res.seo_desc && elSeoDesc) elSeoDesc.value = res.seo_desc;
            if (aiStatus) aiStatus.textContent = '已填入草案，请人工核对后保存。';
            runAnalysis();
          } else if (aiStatus) {
            aiStatus.textContent = (res && res.error) ? res.error : '生成失败，请检查接口配置。';
          }
        })
        .catch(function () {
          if (aiStatus) aiStatus.textContent = '网络请求失败，请稍后重试。';
        })
        .finally(function () {
          aiBtn.disabled = false;
        });
    });
  }

  // Zero-dependency local internal link assistant
  var elLinkRecs = document.getElementById('seokit-link-recs');
  var elInList = document.getElementById('seokit-inlinks-list');
  var elOutList = document.getElementById('seokit-outlinks-list');
  var elInCnt = document.getElementById('seokit-inlinks-count');
  var elOutCnt = document.getElementById('seokit-outlinks-count');
  var btnRefreshLinks = document.getElementById('seokit-links-refresh-btn');

  function insertMarkdownLink(anchorText, url) {
    var safeAnchor = String(anchorText || '').replace(/[\[\]]/g, '').trim() || url;
    var md = '[' + safeAnchor + '](' + url + ')';
    if (elText) {
      var start = typeof elText.selectionStart === 'number' ? elText.selectionStart : elText.value.length;
      var end = typeof elText.selectionEnd === 'number' ? elText.selectionEnd : start;
      var before = elText.value.slice(0, start);
      var after = elText.value.slice(end);
      var needSpaceBefore = before.length > 0 && !/\s$/.test(before);
      elText.value = before + (needSpaceBefore ? ' ' : '') + md + after;
      var pos = before.length + (needSpaceBefore ? 1 : 0) + md.length;
      if (typeof elText.setSelectionRange === 'function') {
        elText.setSelectionRange(pos, pos);
      }
      elText.dispatchEvent(new Event('input', { bubbles: true }));
      runAnalysis();
    }
  }

  function renderEdgeList(container, countEl, items) {
    if (!container) return;
    while (container.firstChild) container.removeChild(container.firstChild);
    if (countEl) countEl.textContent = String(items.length);
    if (!items.length) {
      var emp = document.createElement('div');
      emp.className = 'seokit-link-empty';
      emp.textContent = '暂无记录。';
      container.appendChild(emp);
      return;
    }
    items.forEach(function (it) {
      var row = document.createElement('div');
      row.className = 'seokit-link-edge';
      var t = document.createElement('div');
      t.className = 'seokit-link-edge-title';
      t.textContent = it.title || ('#' + it.cid);
      var a = document.createElement('div');
      a.className = 'seokit-link-edge-anchor';
      a.textContent = it.anchor ? ('锚文本：' + it.anchor) : '无锚文本';
      row.appendChild(t);
      row.appendChild(a);
      container.appendChild(row);
    });
  }

  function loadLinkAssistant() {
    if (!cfg.recommendLinksUrl || !elLinkRecs) return;
    linksLoaded = true;
    while (elLinkRecs.firstChild) elLinkRecs.removeChild(elLinkRecs.firstChild);
    var loading = document.createElement('div');
    loading.className = 'seokit-link-empty';
    loading.textContent = '正在分析站内关联文章…';
    elLinkRecs.appendChild(loading);

    var fd = new FormData();
    fd.append('cid', String(cfg.cid || 0));
    fd.append('title', elTitle ? elTitle.value : '');
    fd.append('text', elText ? elText.value.slice(0, 4000) : '');
    fd.append('focus_kw', elFocus ? elFocus.value : '');
    fetch(cfg.recommendLinksUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        while (elLinkRecs.firstChild) elLinkRecs.removeChild(elLinkRecs.firstChild);
        if (!res || !res.ok) {
          var err = document.createElement('div');
          err.className = 'seokit-link-empty';
          err.textContent = (res && res.error) ? res.error : '加载推荐失败。';
          elLinkRecs.appendChild(err);
          return;
        }
        var recs = Array.isArray(res.recommendations) ? res.recommendations : [];
        if (!recs.length) {
          var none = document.createElement('div');
          none.className = 'seokit-link-empty';
          none.textContent = '暂无新的未引用关联文章建议（可能已全部链接或站内公开文章较少）。';
          elLinkRecs.appendChild(none);
        } else {
          recs.forEach(function (rec) {
            var card = document.createElement('div');
            card.className = 'seokit-link-rec';
            var head = document.createElement('div');
            head.className = 'seokit-link-rec-head';
            var titleEl = document.createElement('strong');
            titleEl.textContent = rec.title;
            var scoreEl = document.createElement('span');
            scoreEl.className = 'seokit-link-score seokit-tabular';
            scoreEl.textContent = '相关度 ' + rec.score + '%';
            head.appendChild(titleEl);
            head.appendChild(scoreEl);
            card.appendChild(head);

            var meta = document.createElement('div');
            meta.className = 'seokit-link-rec-meta';
            (Array.isArray(rec.reasons) ? rec.reasons : []).forEach(function (reason) {
              var badge = document.createElement('span');
              badge.className = 'seokit-link-badge';
              badge.textContent = reason;
              meta.appendChild(badge);
            });
            var inMeta = document.createElement('span');
            inMeta.className = 'seokit-link-inmeta';
            inMeta.textContent = '当前入链：' + rec.incoming_links;
            meta.appendChild(inMeta);
            card.appendChild(meta);

            var actions = document.createElement('div');
            actions.className = 'seokit-link-rec-actions';
            var anchorInput = document.createElement('input');
            anchorInput.type = 'text';
            anchorInput.className = 'seokit-input seokit-link-anchor-input';
            anchorInput.value = rec.anchor || rec.title;
            anchorInput.setAttribute('aria-label', '锚文本');

            var insertBtn = document.createElement('button');
            insertBtn.type = 'button';
            insertBtn.className = 'seokit-btn-ghost seokit-btn-insert';
            insertBtn.textContent = '插入链接';
            insertBtn.addEventListener('click', function () {
              insertMarkdownLink(anchorInput.value, rec.url);
              insertBtn.textContent = '已插入 ✓';
              insertBtn.disabled = true;
            });

            var copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'seokit-btn-ghost';
            copyBtn.textContent = '复制 MD';
            copyBtn.addEventListener('click', function () {
              var md = '[' + (anchorInput.value || rec.title) + '](' + rec.url + ')';
              if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(md).then(function () {
                  copyBtn.textContent = '已复制';
                }).catch(function () {});
              }
            });

            actions.appendChild(anchorInput);
            actions.appendChild(insertBtn);
            actions.appendChild(copyBtn);
            card.appendChild(actions);
            elLinkRecs.appendChild(card);
          });
        }
        renderEdgeList(elInList, elInCnt, Array.isArray(res.incoming) ? res.incoming : []);
        renderEdgeList(elOutList, elOutCnt, Array.isArray(res.outgoing) ? res.outgoing : []);
      })
      .catch(function () {
        while (elLinkRecs.firstChild) elLinkRecs.removeChild(elLinkRecs.firstChild);
        var err = document.createElement('div');
        err.className = 'seokit-link-empty';
        err.textContent = '网络请求失败，请稍后重试。';
        elLinkRecs.appendChild(err);
      });
  }

  if (btnRefreshLinks) {
    btnRefreshLinks.addEventListener('click', function () {
      loadLinkAssistant();
    });
  }

  var elSchemaType = document.getElementById('seokit-schema-type');
  var elSwSchemaFields = document.getElementById('seokit-sw-schema-fields');
  if (elSchemaType && elSwSchemaFields) {
    var syncSwSchemaFields = function () {
      elSwSchemaFields.hidden = elSchemaType.value !== 'SoftwareApplication';
    };
    elSchemaType.addEventListener('change', syncSwSchemaFields);
    syncSwSchemaFields();
  }

  runAnalysis();
  if (elFocus && elFocus.value.trim()) {
    checkCannibalization();
  }
})();
