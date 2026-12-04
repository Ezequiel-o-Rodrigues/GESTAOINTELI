<?php
require_once __DIR__ . '/../config/paths.php';

$nomeEstabelecimento = $nomeEstabelecimento ?? '';
?>
<span class="brand-logo">
    <img
        class="brand-logo__image"
        src="<?= htmlspecialchars(PathConfig::url('assets/ezy-tables-logo.png'), ENT_QUOTES, 'UTF-8') ?>?v=<?= filemtime(__DIR__ . '/../assets/ezy-tables-logo.png') ?>"
        alt="Ezy'Tables by EzzeDev's"
        width="779"
        height="343"
    >
    <?php if (trim((string) $nomeEstabelecimento) !== ''): ?>
        <span class="brand-logo__tenant"><?= htmlspecialchars($nomeEstabelecimento, ENT_QUOTES, 'UTF-8') ?></span>
    <?php endif; ?>
</span>
