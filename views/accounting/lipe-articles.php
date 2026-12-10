<?php
use Luna\Core\View;
use Luna\Service\LipeArticleSummary;
$treatments = ['REVIEW' => 'Da verificare', 'INCLUDE' => 'Incluso', 'EXCLUDE' => 'Escluso'];
?>
<details class="setup-panel"><summary>Classificazione articoli per LIPE · <?= (int) $year ?></summary>
    <p class="help">Impostare i criteri VP2 e VP3 con il commercialista. Non modificano registri, liquidazioni o prospetti già salvati.</p>
    <form method="post" action="/accounting/compliance/lipe/classification" class="form-grid modern-form setup-form">
        <input type="hidden" name="_token" value="<?= $token ?>"><input type="hidden" name="year" value="<?= (int) $year ?>">
        <label class="field"><span>Codice IVA interno</span><input name="vat_code" maxlength="20" required></label>
        <?php foreach (['active_treatment' => 'VP2 · Attive', 'passive_treatment' => 'VP3 · Passive'] as $name => $label): ?>
            <label class="field"><span><?= View::e($label) ?></span><select name="<?= $name ?>"><?php foreach ($treatments as $key => $value): ?><option value="<?= $key ?>"><?= View::e($value) ?></option><?php endforeach; ?></select></label>
        <?php endforeach; ?>
        <label class="field"><span>Motivazione / riferimento</span><input name="reason" maxlength="255" required></label>
        <div class="form-actions"><button type="submit" class="button">Salva classificazione</button></div>
    </form>
    <?php if (!empty($lipeClassifications)): ?><div class="table-wrap" data-no-table-tools><table><thead><tr><th>Codice</th><th>VP2</th><th>VP3</th><th>Motivazione</th></tr></thead><tbody>
    <?php foreach ($lipeClassifications as $classification): ?><tr><td><?= View::e($classification['vat_code']) ?></td><td><?= View::e($treatments[$classification['active_treatment']]) ?></td><td><?= View::e($treatments[$classification['passive_treatment']]) ?></td><td><?= View::e($classification['reason']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</details>
<?php foreach ($lipe as $lipeDetail):
    $snapshot = json_decode((string) $lipeDetail['payload_json'], true) ?: [];
    if (empty($snapshot['article_detail_version'])) continue;
    $checks = json_decode((string) $lipeDetail['validation_json'], true) ?: [];
?>
<details class="setup-panel"><summary>LIPE T<?= (int) $lipeDetail['quarter_number'] ?> · Dettaglio articoli IVA</summary>
    <p class="help">Registrato = incluso + escluso + da classificare. Le righe da classificare rendono il prospetto incompleto.</p>
    <?php if (!empty($checks['errors'])): ?><ul><?php foreach ($checks['errors'] as $issue): ?><li><?= View::e($issue) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <div class="table-wrap" data-no-table-tools><table><thead><tr><th>Mese</th><th>VP2</th><th>VP3</th><th>VP4</th><th>VP5</th></tr></thead><tbody>
    <?php foreach ($snapshot['months'] as $month): ?><tr><td><?= (int) $month['month'] ?></td><td><?= View::money($month['active_operations']) ?></td><td><?= View::money($month['passive_operations']) ?></td><td><?= View::money($month['vat_due']) ?></td><td><?= View::money($month['vat_credit']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="table-wrap" data-no-table-tools><table><thead><tr><?php foreach (LipeArticleSummary::COLUMNS as $label): ?><th><?= View::e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
    <?php foreach ($snapshot['article_details'] as $detail): ?><tr><?php foreach (LipeArticleSummary::COLUMNS as $key => $label): ?><td><?= in_array($key, LipeArticleSummary::AMOUNTS, true) ? View::money($detail[$key]) : View::e($detail[$key]) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table></div>
</details>
<?php endforeach; ?>
