const Toast = {
  show(msg, type = 'info') {
    const el = document.createElement('div');
    el.className = `alert alert-${type}`;
    el.style.cssText = 'position:fixed;top:20px;right:20px;z-index:9999;min-width:260px;max-width:380px;box-shadow:0 8px 24px rgba(0,0,0,.4);animation:fadeIn .2s ease';
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 3500);
  }
};

function openModal(id) {
  const m = document.getElementById(id);
  if (m) m.classList.add('open');
}

function closeModal(id) {
  const m = document.getElementById(id);
  if (m) m.classList.remove('open');
}

document.addEventListener('click', e => {
  if (e.target.classList.contains('modal-overlay')) {
    e.target.classList.remove('open');
  }
});

document.addEventListener('keydown', e => {
  if (e.key === 'Escape') {
    document.querySelectorAll('.modal-overlay.open').forEach(m => m.classList.remove('open'));
  }
});

async function apiRequest(url, method = 'GET', body = null) {
  const opts = { method, headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
  if (body) opts.body = JSON.stringify(body);
  const res = await fetch(url, opts);
  return res.json();
}

function confirm2(msg) {
  return new Promise(resolve => {
    const overlay = document.createElement('div');
    overlay.className = 'modal-overlay open';
    overlay.innerHTML = `
      <div class="modal" style="max-width:380px">
        <div class="modal-header"><span class="modal-title">Confirm</span></div>
        <div class="modal-body" style="font-size:13px">${msg}</div>
        <div class="modal-footer">
          <button class="btn btn-outline" id="c2-no">Cancel</button>
          <button class="btn btn-danger" id="c2-yes">Confirm</button>
        </div>
      </div>`;
    document.body.appendChild(overlay);
    overlay.querySelector('#c2-yes').onclick = () => { overlay.remove(); resolve(true); };
    overlay.querySelector('#c2-no').onclick  = () => { overlay.remove(); resolve(false); };
    overlay.onclick = e => { if (e.target === overlay) { overlay.remove(); resolve(false); } };
  });
}

const Tour = {
  current: 0,
  steps: [
    {
      icon: '🖥️',
      title: 'Welcome to IT Asset Dashboard',
      body: 'This quick tour covers all the key features of the IT Asset Intelligence Platform. Use the arrows to navigate or skip at any time.',
      nav: null,
    },
    {
      icon: '▦',
      title: 'Dashboard',
      body: 'Your live command center. Monitor total hardware requests, current inventory value, pending purchase orders, and low-stock alerts at a glance.',
      nav: 'nav-dashboard',
    },
    {
      icon: '🗄',
      title: 'Stock Inventory',
      body: 'Track every device in your fleet. Edit quantities, prices, and lifecycle years. Color-coded badges instantly flag Critical, Low, or OK stock levels.',
      nav: 'nav-inventory',
    },
    {
      icon: '📋',
      title: 'Hardware Requests',
      body: 'Import SCTASK records via CSV paste or add entries manually. Filter by model, employee type, or task number to analyze demand patterns.',
      nav: 'nav-requests',
    },
    {
      icon: '📈',
      title: 'Demand Forecast',
      body: '3-week moving averages on your SCTASK history project demand 4 weeks ahead. Catch rising trends before they become stockouts.',
      nav: 'nav-forecast',
    },
    {
      icon: '🛒',
      title: 'Purchase Orders',
      body: 'Create, approve, and track POs. Auto-Generate drafts orders for every item below the reorder threshold, sized to 30 days of real demand and routed for human approval.',
      nav: 'nav-orders',
    },
  ],

  init() {
    if (!document.getElementById('tour-overlay')) return;
    this._buildDots();
    document.getElementById('tour-next').addEventListener('click', () => this.next());
    document.getElementById('tour-back').addEventListener('click', () => this.prev());
    document.getElementById('tour-skip').addEventListener('click', () => this.close());
    const helpBtn = document.getElementById('tour-btn-help');
    if (helpBtn) helpBtn.addEventListener('click', () => this.open());
    if (!localStorage.getItem('sstock_tour_v1')) this.open();
  },

  _buildDots() {
    const container = document.getElementById('tour-dots');
    if (!container) return;
    container.innerHTML = '';
    this.steps.forEach((_, i) => {
      const dot = document.createElement('div');
      dot.className = 'tour-dot' + (i === this.current ? ' active' : '');
      dot.addEventListener('click', () => this.goTo(i));
      container.appendChild(dot);
    });
  },

  _render() {
    const s = this.steps[this.current];
    document.getElementById('tour-icon').textContent  = s.icon;
    document.getElementById('tour-title').textContent = s.title;
    document.getElementById('tour-body').textContent  = s.body;
    document.getElementById('tour-counter').textContent = (this.current + 1) + ' / ' + this.steps.length;
    document.getElementById('tour-next').textContent  = this.current === this.steps.length - 1 ? 'Get Started' : 'Next →';
    const backBtn = document.getElementById('tour-back');
    backBtn.style.visibility = this.current === 0 ? 'hidden' : 'visible';
    document.querySelectorAll('.tour-dot').forEach((dot, i) => dot.classList.toggle('active', i === this.current));
    document.querySelectorAll('.nav-link').forEach(el => el.classList.remove('tour-highlight'));
    if (s.nav) {
      const navEl = document.getElementById(s.nav);
      if (navEl) navEl.classList.add('tour-highlight');
    }
  },

  open() {
    this.current = 0;
    this._buildDots();
    this._render();
    document.getElementById('tour-overlay').classList.add('open');
  },

  close() {
    document.getElementById('tour-overlay').classList.remove('open');
    document.querySelectorAll('.nav-link').forEach(el => el.classList.remove('tour-highlight'));
    localStorage.setItem('sstock_tour_v1', '1');
  },

  next() {
    if (this.current === this.steps.length - 1) { this.close(); return; }
    this.current++;
    this._render();
  },

  prev() {
    if (this.current === 0) return;
    this.current--;
    this._render();
  },

  goTo(i) {
    this.current = i;
    this._render();
  },
};

document.addEventListener('DOMContentLoaded', () => Tour.init());

const Chart_defaults = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: {
    legend: { labels: { color: '#7d8590', font: { size: 11 } } },
    tooltip: {
      backgroundColor: '#1c2128',
      borderColor: '#30363d',
      borderWidth: 1,
      titleColor: '#e6edf3',
      bodyColor: '#7d8590',
    }
  },
  scales: {
    x: { ticks: { color: '#7d8590', font: { size: 10 } }, grid: { color: '#21262d' } },
    y: { ticks: { color: '#7d8590', font: { size: 10 } }, grid: { color: '#21262d' } }
  }
};
