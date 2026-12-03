<?php
$nomeEstabelecimento = $nomeEstabelecimento ?? '';
$logoClasses = 'brand-logo' . (!empty($logoLoading) ? ' is-loading' : '');
?>
<span class="<?= htmlspecialchars($logoClasses, ENT_QUOTES, 'UTF-8') ?>">
    <svg class="brand-logo__emblem" viewBox="0 0 72 72" role="img" aria-label="Ezy'Tables">
        <rect class="brand-logo__background" x="1" y="1" width="70" height="70" rx="18" />
        <g id="ondas" class="brand-logo__waves" fill="none" stroke="#ffffff" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round">
            <path d="M7 28V20A13 13 0 0 1 20 7h14C20 12 12 21 9 34v12c0 10 5 17 13 19" />
            <path d="M7 41c3-16 13-27 30-34h7C32 19 25 31 25 42c0 8 4 14 12 18" />
            <path d="M13 57c4-12 12-19 25-24 8-3 13-9 15-17a13 13 0 0 1 12 13c0 15-11 24-25 29-8 3-13 6-16 10" />
            <path d="M37 7h15a13 13 0 0 1 13 13v4" />
            <path d="M38 64c12-2 23-8 27-19v9a13 13 0 0 1-13 13H29" />
        </g>
        <g class="brand-logo__plate-enter">
            <g id="prato" class="brand-logo__plate" fill="none" stroke="#6EE7B7" stroke-width="2.6">
                <ellipse class="brand-logo__colored" cx="43" cy="48" rx="12" ry="8" />
                <ellipse cx="43" cy="48" rx="8" ry="5" stroke="#ffffff" stroke-width="1.8" />
            </g>
        </g>
        <g class="brand-logo__cutlery-enter">
            <g id="talheres" class="brand-logo__cutlery" fill="none" stroke-linecap="round" stroke-linejoin="round" stroke-width="2">
                <path class="brand-logo__colored" d="M56 34v8m-4-8v5a4 4 0 0 0 8 0v-5m-4 9v11" stroke="#38BDF8" />
                <path class="brand-logo__colored" d="M49 35v8m-3-8v4a3 3 0 0 0 6 0v-4m-3 8v11" stroke="#6EE7B7" />
            </g>
        </g>
    </svg>
    <span class="brand-logo__copy">
        <span class="brand-logo__name">Ezy<span class="brand-logo__apostrophe">’</span>Tables</span>
        <span class="brand-logo__byline">by EzzeDev’s</span>
    </span>
    <?php if (trim((string) $nomeEstabelecimento) !== ''): ?>
        <span class="brand-logo__tenant"><?= htmlspecialchars($nomeEstabelecimento, ENT_QUOTES, 'UTF-8') ?></span>
    <?php endif; ?>
</span>
