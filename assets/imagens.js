/* SUDS Planner: tela Mídia → WebP (SUDS). Fala só com a REST do próprio site (suds/v1/imagens, nonce do WordPress). */
(function () {
  var cfg = window.sudsWebp || {};
  var app = document.getElementById('suds-webp-app');
  if (!app || !cfg.api) { return; }
  var estado = { situacao: 'todas', pagina: 1, busca: '', resumo: null, ocupado: false, parar: false };
  var nf0 = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 0 });
  var nf1 = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
  // por que um tamanho ficou no original (item.motivo, plugin 1.9.2+)
  var MOTIVO = { outro: 'Já havia um WebP de outro conversor: o SUDS não troca nem apaga esse arquivo',
                 sem_perda: 'O servidor só grava WebP com perda (sem perda a partir do PHP 8.1): o PNG fica como está' };
  var SIT = { convertida: ['Convertida', 'ok'], mantida: ['Original mantido', 'cinza'], pendente: ['Pendente', 'amarelo'],
    erro: ['Erro', 'erro'], nao: ['Não converte', 'cinza'] };

  function url(caminho, params) {
    var u = cfg.api + (caminho || '');
    var qs = Object.keys(params || {}).filter(function (k) { return params[k] !== '' && params[k] != null; })
      .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
    return qs ? u + (u.indexOf('?') === -1 ? '?' : '&') + qs : u;
  }
  function api(caminho, corpo, params) {
    return fetch(url(caminho, params), { method: corpo ? 'POST' : 'GET', credentials: 'same-origin',
      headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' }, body: corpo ? JSON.stringify(corpo) : undefined })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) {
          if (!r.ok) { throw new Error(j.message || ('o site respondeu ' + r.status)); }
          return j;
        });
      });
  }
  function el(tag, attrs) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'texto') { e.textContent = attrs[k]; } else if (k === 'classe') { e.className = attrs[k]; } else if (k.slice(0, 2) === 'on') {
        e.addEventListener(k.slice(2), attrs[k]);
      } else if (attrs[k] !== false && attrs[k] != null) { e.setAttribute(k, attrs[k] === true ? '' : attrs[k]); }
    });
    var poe = function (c) {
      if (c == null || c === false) { return; }
      if (Array.isArray(c)) { c.forEach(poe); return; }
      e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
    };
    for (var i = 2; i < arguments.length; i++) { poe(arguments[i]); }
    return e;
  }
  function tam(b) {
    if (!b) { return '—'; }
    return b < 1048576 ? nf0.format(Math.max(1, Math.round(b / 1024))) + ' KB' : nf1.format(b / 1048576) + ' MB';
  }
  function aviso(txt, tipo) {
    var a = document.getElementById('sw-avisos');
    a.textContent = '';
    if (txt) { a.appendChild(el('div', { classe: 'notice inline notice-' + (tipo || 'error') }, el('p', { texto: txt }))); }
  }

  // ---------- montagem ----------
  function monta() {
    app.textContent = '';
    app.appendChild(el('div', { id: 'sw-avisos' }));
    app.appendChild(el('div', { id: 'sw-cards', classe: 'sw-cards' }));
    var q = el('input', { type: 'number', id: 'sw-q', min: 50, max: 95, step: 1, classe: 'small-text' });
    app.appendChild(el('div', { classe: 'sw-config' },
      el('label', {}, el('input', { type: 'checkbox', id: 'sw-ativo' }), ' Usar as versões WebP no site'),
      el('label', {}, el('input', { type: 'checkbox', id: 'sw-auto' }), ' Converter sozinho as imagens novas'),
      el('label', {}, 'Qualidade das fotos ', q),
      el('button', { type: 'button', classe: 'button', onclick: salvar }, 'Salvar'),
      el('p', { classe: 'description', texto: '86 é o padrão: tão fiel ao original quanto o JPG que o site já mostra e uns 30% mais leve (82 deixa mais leve, quase igual). Vale para as próximas conversões; ' +
        'PNG de logo, arte com texto ou print vai sem perda; PNG que é foto vai como foto. Para refazer uma imagem em outra qualidade, reverta e converta de novo: ' +
        'a cópia nova sai do original.' })));
    app.appendChild(el('div', { classe: 'sw-acoes' },
      el('button', { type: 'button', id: 'sw-converter', classe: 'button button-primary', onclick: converterTodas }, 'Converter as pendentes'),
      el('button', { type: 'button', id: 'sw-reverter', classe: 'button', onclick: reverterTodas }, 'Reverter todas'),
      el('span', { id: 'sw-progresso', classe: 'sw-progresso', hidden: true },
        el('progress', { max: 100, value: 0 }), el('span', { classe: 'sw-prog-txt' }),
        el('button', { type: 'button', classe: 'button-link', onclick: function () { estado.parar = true; } }, 'Parar'))));
    var busca = el('input', { type: 'search', id: 'sw-busca', placeholder: 'Buscar pelo nome' });
    busca.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); estado.busca = busca.value.trim(); estado.pagina = 1; carrega(); } });
    app.appendChild(el('div', { classe: 'sw-filtros' }, el('ul', { id: 'sw-abas', classe: 'subsubsub' }), el('p', { classe: 'search-box' }, busca)));
    app.appendChild(el('table', { classe: 'widefat striped sw-tabela' },
      el('thead', {}, el('tr', {}, ['Original', 'WebP', 'Imagem', 'Tamanho', 'Economia', 'Situação', ''].map(function (t) { return el('th', { texto: t }); }))),
      el('tbody', { id: 'sw-linhas' })));
    app.appendChild(el('div', { id: 'sw-paginas', classe: 'tablenav bottom' }));
  }

  function mostraResumo(r) {
    estado.resumo = r;
    var cards = document.getElementById('sw-cards');
    cards.textContent = '';
    [['Imagens JPG e PNG', nf0.format(r.total)], ['Convertidas', nf0.format(r.convertidas)], ['Pendentes', nf0.format(r.pendentes)],
      ['Original mantido', nf0.format(r.mantidas)], ['Com erro', nf0.format(r.erros)],
      ['Economia', r.bytes_antes ? tam(r.bytes_antes - r.bytes_depois) + ' (' + nf1.format(r.economia) + '%)' : '—']]
      .forEach(function (c) { cards.appendChild(el('div', { classe: 'sw-card' }, el('span', { texto: c[0] }), el('b', { texto: c[1] }))); });
    document.getElementById('sw-ativo').checked = !!r.ativo;
    document.getElementById('sw-auto').checked = !!r.auto;
    if (document.activeElement !== document.getElementById('sw-q')) { document.getElementById('sw-q').value = r.qualidade; }
    var bloqueado = r.conflito || !r.suporte;
    document.getElementById('sw-converter').textContent = 'Converter as pendentes (' + nf0.format(r.pendentes) + ')';
    document.getElementById('sw-converter').disabled = estado.ocupado || bloqueado || !r.pendentes;
    document.getElementById('sw-reverter').disabled = estado.ocupado || !(r.convertidas + r.mantidas + r.erros);
    if (r.conflito) {
      aviso('O site já usa o ' + r.conflito + ' para WebP: o SUDS Planner não converte nem troca as imagens enquanto ele estiver ativo.', 'warning');
    } else if (!r.suporte) {
      aviso('O servidor do site não grava WebP (o PHP não tem o Imagick nem o GD com WebP). Peça à hospedagem para ligar.', 'warning');
    } else if (r.fila) {
      aviso('Convertendo em segundo plano (pedido pelo Planner). Esta tela mostra o andamento ao recarregar.', 'info');
    } else if (!r.ativo && r.convertidas) {
      aviso('As cópias WebP existem, mas o site está mostrando os originais ("Usar as versões WebP no site" desligado).', 'warning');
    }
    var abas = document.getElementById('sw-abas');
    abas.textContent = '';
    [['todas', 'Todas', r.total], ['convertidas', 'Convertidas', r.convertidas], ['pendentes', 'Pendentes', r.pendentes],
      ['mantidas', 'Original mantido', r.mantidas], ['erros', 'Com erro', r.erros]].forEach(function (a, i) {
      var link = el('a', { href: '#', classe: estado.situacao === a[0] ? 'current' : '', onclick: function (ev) {
        ev.preventDefault(); estado.situacao = a[0]; estado.pagina = 1; carrega();
      } }, a[1] + ' ', el('span', { classe: 'count', texto: '(' + nf0.format(a[2]) + ')' }));
      abas.appendChild(el('li', {}, link, i < 4 ? ' | ' : ''));
    });
  }

  function linha(it) {
    var s = SIT[it.situacao] || [it.situacao, 'cinza'];
    var orig = el('a', { href: it.url, target: '_blank', rel: 'noopener', title: 'Abrir o original' }, el('img', { src: it.miniatura, alt: '', loading: 'lazy' }));
    var webp = it.miniatura_webp ? el('a', { href: it.url_webp || it.miniatura_webp, target: '_blank', rel: 'noopener', title: 'Abrir o WebP' },
      el('img', { src: it.miniatura_webp, alt: '', loading: 'lazy' })) : el('span', { classe: 'sw-vazio', texto: '—' });
    var acoes = el('td', { classe: 'sw-acoes-linha' });
    if (it.situacao === 'pendente' || it.situacao === 'erro') {
      acoes.appendChild(el('button', { type: 'button', classe: 'button button-small', onclick: function (ev) { umaImagem(ev.target, 'converter', it.id); } },
        it.situacao === 'erro' ? 'Tentar de novo' : 'Converter'));
    }
    if (it.situacao === 'convertida' || it.situacao === 'mantida' || it.situacao === 'erro') {
      acoes.appendChild(el('button', { type: 'button', classe: 'button button-small', onclick: function (ev) { umaImagem(ev.target, 'reverter', it.id); } }, 'Reverter'));
    }
    if (it.url_webp) { acoes.appendChild(el('button', { type: 'button', classe: 'button-link', onclick: function () { compara(it); } }, 'Comparar')); }
    var antes = it.total_antes || it.bytes;
    return el('tr', {},
      el('td', { classe: 'sw-mini' }, orig),
      el('td', { classe: 'sw-mini' }, webp),
      el('td', {}, el('b', { texto: it.titulo || it.arquivo }), el('br'),
        el('span', { classe: 'sw-sub', texto: it.arquivo + ' · ' + it.largura + '×' + it.altura + ' · ' + it.tamanhos + ' tamanhos' })),
      el('td', {}, tam(it.bytes) + (it.bytes_webp ? ' → ' + tam(it.bytes_webp) : ''), el('br'),
        el('span', { classe: 'sw-sub', texto: it.total_antes ? 'todos os tamanhos: ' + tam(antes) + ' → ' + tam(it.total_depois) : '' })),
      el('td', { texto: it.economia > 0 ? '−' + nf1.format(it.economia) + '%' : '—' }),
      el('td', {}, el('span', { classe: 'sw-sit sw-' + s[1], title: it.erro || (it.situacao === 'mantida' ? MOTIVO[it.motivo] || 'O WebP não ficou menor: o site segue com o original' : ''), texto: s[0] }),
        it.qualidade ? el('span', { classe: 'sw-sub', texto: ' ' + (it.qualidade === 'sem_perda' ? 'sem perda' : 'qualidade ' + it.qualidade) }) : null),
      acoes);
  }

  function paginas(j) {
    var p = document.getElementById('sw-paginas');
    p.textContent = '';
    if (j.paginas <= 1) { return; }
    var vai = function (n) { return function () { estado.pagina = n; carrega(); }; };
    p.appendChild(el('div', { classe: 'tablenav-pages' },
      el('span', { classe: 'displaying-num', texto: nf0.format(j.total) + ' imagens' }), ' ',
      el('button', { type: 'button', classe: 'button', disabled: j.pagina <= 1, onclick: vai(j.pagina - 1) }, '‹'), ' ',
      el('span', { texto: 'página ' + j.pagina + ' de ' + j.paginas }), ' ',
      el('button', { type: 'button', classe: 'button', disabled: j.pagina >= j.paginas, onclick: vai(j.pagina + 1) }, '›')));
  }

  function carrega() {
    return api('', null, { situacao: estado.situacao, pagina: estado.pagina, busca: estado.busca, por_pagina: 30 }).then(function (j) {
      mostraResumo(j.resumo);
      var tb = document.getElementById('sw-linhas');
      tb.textContent = '';
      if (!j.itens.length) { tb.appendChild(el('tr', {}, el('td', { colspan: 7, texto: 'Nenhuma imagem aqui.' }))); }
      j.itens.forEach(function (it) { tb.appendChild(linha(it)); });
      paginas(j);
    }).catch(function (e) { aviso(e.message); });
  }

  // ---------- ações ----------
  function salvar() {
    api('', { ativo: document.getElementById('sw-ativo').checked, auto: document.getElementById('sw-auto').checked,
      qualidade: parseInt(document.getElementById('sw-q').value, 10) || 86 })
      .then(function (j) { mostraResumo(j.resumo); aviso('Salvo.', 'success'); }).catch(function (e) { aviso(e.message); });
  }

  function umaImagem(botao, acao, id) {
    botao.disabled = true;
    api('/' + acao, { ids: [id], de_novo: true }).then(function (j) {
      var f = (j.feitas || [])[0];
      if (f && f.erro && acao === 'converter') { aviso(f.erro); }
      return carrega();
    }).catch(function (e) { botao.disabled = false; aviso(e.message); });
  }

  function progresso(feitas, total, txt) {
    var p = document.getElementById('sw-progresso');
    p.hidden = total < 0;
    p.querySelector('progress').value = total > 0 ? Math.round(100 * feitas / total) : 0;
    p.querySelector('.sw-prog-txt').textContent = txt;
  }

  function emLote(caminho, corpo, restam, rotulo) {
    estado.ocupado = true;
    estado.parar = false;
    var total = restam(estado.resumo) || 1;
    var feitas = 0, erros = 0, antes = total, parado = 0;
    aviso('');
    progresso(0, total, rotulo + '…');
    var passo = function () {
      return api(caminho, corpo).then(function (j) {
        feitas += (j.feitas || []).length;
        erros += (j.feitas || []).filter(function (f) { return f.erro; }).length;
        mostraResumo(j.resumo);
        var falta = restam(j.resumo, j);
        progresso(total - falta, total, rotulo + ': ' + nf0.format(feitas) + ' de ' + nf0.format(total) + (erros ? ' (' + erros + ' com erro)' : ''));
        // três lotes seguidos sem diminuir o que falta: para (nada de repetir para sempre o que não sai)
        parado = falta < antes ? 0 : parado + 1;
        antes = falta;
        if (parado >= 3) { aviso('Parei: os últimos lotes não diminuíram o que falta. Veja a aba Com erro.', 'warning'); return null; }
        if (!estado.parar && falta > 0 && (j.feitas || []).length) { return passo(); }
        return null;
      });
    };
    return passo().catch(function (e) { aviso(e.message); }).then(function () {
      estado.ocupado = false;
      progresso(0, -1, '');
      return carrega();
    });
  }

  function converterTodas() {
    emLote('/converter', { segundos: 12 }, function (r) { return r.pendentes; }, 'Convertendo');
  }

  function reverterTodas() {
    // eslint-disable-next-line no-alert
    if (!window.confirm('Apagar todas as cópias WebP? O site volta a mostrar os originais na hora (os originais nunca foram mexidos).')) { return; }
    emLote('/reverter', { todas: true, segundos: 12 }, function (r, j) { return j ? j.restantes : r.convertidas + r.mantidas + r.erros; }, 'Revertendo');
  }

  function compara(it) {
    var fecha = function () { fundo.remove(); document.removeEventListener('keydown', esc); };
    var esc = function (ev) { if (ev.key === 'Escape') { fecha(); } };
    var lado = function (titulo, src, bytes) {
      return el('figure', {}, el('figcaption', { texto: titulo + ' · ' + tam(bytes) }), el('img', { src: src, alt: titulo }));
    };
    var fundo = el('div', { classe: 'sw-compara', onclick: function (ev) { if (ev.target === fundo) { fecha(); } } },
      el('div', { classe: 'sw-compara-caixa' },
        el('div', { classe: 'sw-compara-topo' }, el('b', { texto: it.titulo || it.arquivo }),
          el('button', { type: 'button', classe: 'button', onclick: fecha }, 'Fechar')),
        el('div', { classe: 'sw-compara-lados' }, lado('Original', it.url, it.bytes), lado('WebP', it.url_webp, it.bytes_webp))));
    document.body.appendChild(fundo);
    document.addEventListener('keydown', esc);
  }

  monta();
  carrega();
}());
