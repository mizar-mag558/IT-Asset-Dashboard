    </div><!-- .content-area -->
  </main>
</div><!-- .layout -->

<div id="tour-overlay" class="tour-overlay">
  <div class="tour-card">
    <div class="tour-counter" id="tour-counter">1 / 7</div>
    <div class="tour-icon" id="tour-icon">🖥️</div>
    <div class="tour-title" id="tour-title"></div>
    <div class="tour-body" id="tour-body"></div>
    <div class="tour-dots" id="tour-dots"></div>
    <div class="tour-actions">
      <button class="btn btn-outline btn-sm" id="tour-skip">Skip tour</button>
      <div style="display:flex;gap:8px">
        <button class="btn btn-outline btn-sm" id="tour-back">← Back</button>
        <button class="btn btn-primary btn-sm" id="tour-next">Next →</button>
      </div>
    </div>
  </div>
</div>

<script src="<?= h($basePath) ?>/assets/js/main.js?v=1"></script>
</body>
</html>
