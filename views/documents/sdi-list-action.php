<?php
use Luna\Core\Csrf;
use Luna\Core\View;
use Luna\Service\EinvoiceService;

$documentStatus = (string) $document['status'];
$sdiStatus = (string) ($transmission['status'] ?? '');
$historical = $documentStatus === 'HISTORICAL';
$emitDraft = $transmission === null && $documentStatus === 'DRAFT';
$canSend = $canManageSdi && !$historical && ($emitDraft || (
    in_array($documentStatus, ['ISSUED', 'REJECTED'], true)
    && ($transmission === null || EinvoiceService::isRetryable($sdiStatus))
));
$canRefresh = $canManageSdi && !$historical && !empty($transmission['external_id']);
$documentUrl = '/documents/' . rawurlencode($type) . '/' . (int) $document['id'];
$badge = match ($sdiStatus) {
    'DELIVERED' => 'accepted',
    'REJECTED', 'REJECTED_BY_SDI', 'SEND_FAILED', 'SDI_ERROR', 'ERROR' => 'error',
    'NOT_DELIVERED', 'DELIVERY_IMPOSSIBLE', 'TERMS_EXPIRED' => 'overdue',
    'SENT', 'ACCEPTED_BY_SDI', 'QUEUED', 'SENDING' => 'pending',
    default => 'draft',
};
?>
<?php if ($transmission !== null): ?>
    <a class="badge status-<?= $badge ?>" href="<?= View::e($documentUrl) ?>#trasmissione-sdi"><?= View::e(View::label($sdiStatus)) ?></a>
    <?php if (!empty($transmission['sdi_id'])): ?><small class="cell-subtitle">ID SdI: <?= View::e($transmission['sdi_id']) ?></small><?php endif; ?>
<?php elseif (!$canSend): ?>
    <span class="muted"><?= $historical ? 'Storico' : 'Non trasmesso' ?></span>
<?php endif; ?>
<?php if ($canSend): ?>
    <form method="post" action="<?= View::e($documentUrl) ?>/sdi-send" data-confirm="<?= View::e(($emitDraft ? 'Confermi l’emissione in Luna e l’invio allo SdI per ' : 'Confermi la trasmissione allo SdI per ') . $document['number'] . '?') ?>">
        <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
        <input type="hidden" name="from_list" value="1">
        <?php if ($emitDraft): ?><input type="hidden" name="emit_draft" value="1"><?php endif; ?>
        <button class="button <?= $transmission === null ? 'primary' : 'ghost' ?> compact-button" type="submit"><?= $emitDraft ? 'Emetti e invia allo SdI' : ($transmission === null ? 'Invia allo SdI' : 'Reinvia correzione') ?></button>
    </form>
<?php elseif ($canRefresh): ?>
    <form method="post" action="<?= View::e($documentUrl) ?>/sdi-sync">
        <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
        <input type="hidden" name="from_list" value="1">
        <button class="table-action" type="submit">Aggiorna stato SdI</button>
    </form>
<?php endif; ?>
