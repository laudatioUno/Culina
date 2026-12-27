<?php defined('CULINA_ROOT') || exit; ?>
<div class="pagehead">
    <div>
        <h1>Rezeptbilder</h1>
        <p class="muted"><?= $recipes ? count($recipes) . ' ' . (count($recipes) === 1 ? 'Rezept' : 'Rezepte') . ' ohne Bild' : 'Alle ausgewählten Rezepte haben ein Bild.' ?></p>
    </div>
    <a class="btn ghost" href="<?= h(url('recipes')) ?>">Zu den Rezepten</a>
</div>

<?php if ($recipes && !$enabled): ?>
    <p class="hint">Die Bildgenerierung ist nicht eingerichtet. Trage dazu <code>cloudflare_account_id</code> und <code>cloudflare_api_token</code> in <code>config.php</code> ein.</p>
<?php elseif ($recipes): ?>
<div data-image-queue<?= $autostart ? ' data-autostart' : '' ?>>
    <p class="hint">Die Bilder entstehen nacheinander, meist in wenigen Sekunden pro Bild. Lass diese Seite so lange offen.</p>
    <div class="btnrow image-queue-bar">
        <button type="button" class="btn primary" data-queue-start>Bilder erzeugen</button>
        <button type="button" class="btn" data-queue-stop hidden>Nach diesem Bild anhalten</button>
        <span class="small muted" data-queue-status role="status"></span>
    </div>
    <ul class="list">
        <?php foreach ($recipes as $r): ?>
        <li class="list-row">
            <form method="post" action="<?= h(url('images')) ?>" class="image-job" data-image-job>
                <?= csrf_field() ?>
                <input type="hidden" name="a" value="image_generate">
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <span class="thumb" data-job-thumb></span>
                <span class="image-job-text">
                    <a class="list-title" href="<?= h(url('recipe', ['id' => $r['id']])) ?>"><?= h($r['title']) ?></a>
                    <span class="small muted" data-job-status>Noch kein Bild</span>
                </span>
            </form>
        </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
