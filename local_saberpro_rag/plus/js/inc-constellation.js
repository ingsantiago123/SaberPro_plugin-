/*! inc-constellation.js -- Fondo de nodos conectados de INCConnection Plus (canvas, sin dependencias)
 *  Replica el componente original (React + SVG): 30 nodos que rebotan lentamente, lineas cuando
 *  la distancia es menor a 150 px (opacidad = (1 - d/150) * 0.3), halo que pulsa cada 3 s.
 *  Uso:  <canvas class="inc-constellation" data-inc="constellation" data-nodes="30"></canvas>
 *        dentro de un contenedor con tamano (.inc-bg-stage). Tambien crea las 20 particulas:
 *        <div data-inc="particles" data-count="20"></div>
 */
(function () {
  'use strict';
  var CYAN = '#65CBE3', BLUE = '#0B349D', LINK_DIST = 150, TICK_MS = 50;   // el original mueve los nodos cada 50 ms

  function Constellation(canvas) {
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.n = parseInt(canvas.getAttribute('data-nodes') || '30', 10);
    this.nodes = [];
    this.reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    this.running = false;
    this.last = 0;
    this.resize = this.resize.bind(this);
    this.frame = this.frame.bind(this);
    this.resize();
    for (var i = 0; i < this.n; i++) {
      this.nodes.push({ x: Math.random() * this.w, y: Math.random() * this.h, vx: (Math.random() - 0.5) * 0.3, vy: (Math.random() - 0.5) * 0.3, phase: i * 0.1 });
    }
    if (window.ResizeObserver) new ResizeObserver(this.resize).observe(canvas.parentElement || canvas); else window.addEventListener('resize', this.resize);
    document.addEventListener('visibilitychange', function () { this.visibilityChanged(); }.bind(this));
    this.start();
  }
  Constellation.prototype.resize = function () {
    var p = this.canvas.parentElement || this.canvas, dpr = Math.min(window.devicePixelRatio || 1, 2);
    this.w = Math.max(1, p.clientWidth); this.h = Math.max(1, p.clientHeight);
    this.canvas.width = this.w * dpr; this.canvas.height = this.h * dpr;
    this.canvas.style.width = this.w + 'px'; this.canvas.style.height = this.h + 'px';
    this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    if (this.reduced) this.draw(0);
  };
  Constellation.prototype.start = function () { if (this.reduced || this.running) return; this.running = true; this.last = performance.now(); requestAnimationFrame(this.frame); };
  Constellation.prototype.visibilityChanged = function () { if (document.hidden) this.running = false; else this.start(); };
  Constellation.prototype.frame = function (t) {
    if (!this.running) return;
    var dt = t - this.last; this.last = t;
    var k = dt / TICK_MS;                                   // 1 "tick" original = 50 ms
    for (var i = 0; i < this.nodes.length; i++) {
      var n = this.nodes[i];
      n.x += n.vx * k; n.y += n.vy * k;
      if (n.x <= 0 || n.x >= this.w) { n.vx = -n.vx; n.x = Math.max(0, Math.min(this.w, n.x)); }
      if (n.y <= 0 || n.y >= this.h) { n.vy = -n.vy; n.y = Math.max(0, Math.min(this.h, n.y)); }
    }
    this.draw(t / 1000);
    requestAnimationFrame(this.frame);
  };
  Constellation.prototype.draw = function (sec) {
    var c = this.ctx, nodes = this.nodes, i, j;
    c.clearRect(0, 0, this.w, this.h);
    c.lineWidth = 1; c.strokeStyle = CYAN;
    for (i = 0; i < nodes.length; i++) for (j = i + 1; j < nodes.length; j++) {
      var dx = nodes[i].x - nodes[j].x, dy = nodes[i].y - nodes[j].y, d = Math.sqrt(dx * dx + dy * dy);
      if (d < LINK_DIST) { c.globalAlpha = (1 - d / LINK_DIST) * 0.3; c.beginPath(); c.moveTo(nodes[i].x, nodes[i].y); c.lineTo(nodes[j].x, nodes[j].y); c.stroke(); }
    }
    for (i = 0; i < nodes.length; i++) {
      var n = nodes[i];
      var u = (((sec - n.phase) % 3) + 3) % 3 / 3;            // ciclo de 3 s con retardo por nodo
      var e = 0.5 - 0.5 * Math.cos(u * 2 * Math.PI);          // easeInOut 0 -> 1 -> 0
      var scale = 1 + 0.5 * e, alpha = 0.2 + 0.2 * e, r = 8 * scale;
      var g = c.createRadialGradient(n.x, n.y, 0, n.x, n.y, r);
      g.addColorStop(0, 'rgba(101,203,227,0.8)'); g.addColorStop(1, 'rgba(11,52,157,0)');
      c.globalAlpha = alpha; c.fillStyle = g; c.beginPath(); c.arc(n.x, n.y, r, 0, Math.PI * 2); c.fill();
      c.globalAlpha = 0.8; c.fillStyle = CYAN; c.beginPath(); c.arc(n.x, n.y, 3, 0, Math.PI * 2); c.fill();
    }
    c.globalAlpha = 1;
  };

  function makeParticles(box) {
    var count = parseInt(box.getAttribute('data-count') || '20', 10);
    for (var i = 0; i < count; i++) {
      var s = document.createElement('span');
      s.className = 'inc-particle';
      s.style.left = (Math.random() * 100) + '%'; s.style.top = (Math.random() * 100) + '%';
      s.style.animationDuration = (8 + Math.random() * 4).toFixed(2) + 's';
      s.style.setProperty('--inc-delay', (Math.random() * 5).toFixed(2) + 's');
      box.appendChild(s);
    }
    box.style.position = 'absolute'; box.style.inset = '0';
  }

  function init(root) {
    (root || document).querySelectorAll('canvas[data-inc="constellation"]').forEach(function (c) { if (!c._inc) c._inc = new Constellation(c); });
    (root || document).querySelectorAll('[data-inc="particles"]').forEach(function (b) { if (!b._inc) { b._inc = true; makeParticles(b); } });
  }
  window.IncConstellation = { init: init };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(); }); else init();
})();
