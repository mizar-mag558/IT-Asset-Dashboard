<?php
require_once __DIR__ . '/../includes/auth_check.php';
$pageTitle = 'My Profile';
$user = currentUser();

include __DIR__ . '/../includes/header.php';
?>

<div class="two-col">
  <div>
    <div class="card">
      <div class="card-title"><span>👤</span> Profile Information</div>
      <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px">
        <div class="user-avatar" style="width:72px;height:72px;font-size:28px">
          <?php if (!empty($user['avatar_url'])): ?>
            <img src="<?= h($user['avatar_url']) ?>" alt="avatar">
          <?php else: ?>
            <?= strtoupper(mb_substr($user['name'], 0, 1)) ?>
          <?php endif; ?>
        </div>
        <div>
          <div style="font-size:18px;font-weight:700"><?= h($user['name']) ?></div>
          <div style="font-size:13px;color:var(--muted)"><?= h($user['email']) ?></div>
          <span class="badge <?= $user['role'] === 'admin' ? 'badge-warning' : 'badge-info' ?>" style="margin-top:4px">
            <?= ucfirst(h($user['role'])) ?>
          </span>
        </div>
      </div>
      <div class="alert alert-info">This profile view is currently session-based while the app is aligned to the live Railway schema.</div>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="card-title"><span>📊</span> Account Activity</div>
      <div class="kpi-grid" style="grid-template-columns:repeat(2,minmax(0,1fr))">
        <div class="kpi-card" style="margin-bottom:0">
          <div class="kpi-label">Signed In As</div>
          <div class="kpi-value" style="font-size:18px"><?= h($user['email']) ?></div>
        </div>
        <div class="kpi-card" style="margin-bottom:0">
          <div class="kpi-label">Role</div>
          <div class="kpi-value" style="font-size:22px"><?= ucfirst(h($user['role'])) ?></div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
