/* ============================================================================
 * HMS Interactive Layer — Magic UI Spotlight, Number Ticker & UI Controls
 * Pure Vanilla JS · Zero Dependencies · Respects prefers-reduced-motion
 * ============================================================================ */

(function () {
  'use strict';

  const prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // 1) Magic Card radial spotlight cursor tracking
  document.querySelectorAll('.magic-card').forEach(function (card) {
    card.addEventListener('pointermove', function (e) {
      const rect = card.getBoundingClientRect();
      const x = e.clientX - rect.left;
      const y = e.clientY - rect.top;
      card.style.setProperty('--spot-x', x + 'px');
      card.style.setProperty('--spot-y', y + 'px');
    }, { passive: true });
  });

  // 2) Magic UI Number Ticker
  function animateTicker(el) {
    const target = parseFloat(el.getAttribute('data-ticker') || '0');
    const decimals = parseInt(el.getAttribute('data-decimals') || '0', 10);
    const suffix = el.getAttribute('data-suffix') || '';

    if (prefersReduced || isNaN(target)) {
      el.textContent = target.toLocaleString('en-US', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
      }) + suffix;
      return;
    }

    const duration = 680;
    const startTime = performance.now();

    function frame(now) {
      const progress = Math.min(1, (now - startTime) / duration);
      // easeOutExpo
      const eased = progress === 1 ? 1 : 1 - Math.pow(2, -10 * progress);
      const val = target * eased;
      el.textContent = val.toLocaleString('en-US', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
      }) + suffix;
      if (progress < 1) requestAnimationFrame(frame);
    }
    requestAnimationFrame(frame);
  }

  document.querySelectorAll('[data-ticker]').forEach(animateTicker);

  // 3) Mobile Sidebar Drawer
  const drawerBtn = document.getElementById('hms-menu-btn');
  const sidebar = document.getElementById('hms-sidebar');
  const backdrop = document.getElementById('hms-sidebar-backdrop');

  function setDrawer(open) {
    if (!sidebar || !backdrop) return;
    if (open) {
      sidebar.classList.remove('translate-x-full');
      backdrop.classList.remove('hidden');
      document.body.classList.add('overflow-hidden');
    } else {
      sidebar.classList.add('translate-x-full');
      backdrop.classList.add('hidden');
      document.body.classList.remove('overflow-hidden');
    }
  }

  if (drawerBtn) drawerBtn.addEventListener('click', () => setDrawer(true));
  if (backdrop) backdrop.addEventListener('click', () => setDrawer(false));

  // 4) Flash dismiss
  document.querySelectorAll('[data-dismiss-flash]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const box = btn.closest('[data-flash-box]');
      if (box) box.remove();
    });
  });

  // 5) Confirm dangerous actions
  document.querySelectorAll('form[data-confirm], button[data-confirm], a[data-confirm]').forEach(function (el) {
    const evt = el.tagName === 'FORM' ? 'submit' : 'click';
    el.addEventListener(evt, function (e) {
      const msg = el.getAttribute('data-confirm') || 'هل أنت متأكد؟';
      if (!window.confirm(msg)) {
        e.preventDefault();
      }
    });
  });

  // 6) Modal toggles
  document.querySelectorAll('[data-modal-open]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const id = btn.getAttribute('data-modal-open');
      const modal = document.getElementById(id);
      if (modal) modal.classList.remove('hidden');
    });
  });

  document.querySelectorAll('[data-modal-close]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const modal = btn.closest('.hms-modal');
      if (modal) modal.classList.add('hidden');
    });
  });

  // 7) Live table quick filter
  document.querySelectorAll('[data-table-filter]').forEach(function (input) {
    const targetId = input.getAttribute('data-table-filter');
    const table = document.getElementById(targetId);
    if (!table) return;
    input.addEventListener('input', function () {
      const q = input.value.trim().toLowerCase();
      table.querySelectorAll('tbody tr').forEach(function (row) {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(q) ? '' : 'none';
      });
    });
  });
})();
