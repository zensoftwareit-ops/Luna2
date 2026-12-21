<?php
use Luna\Core\View;
$conversionPath = '/documents/' . rawurlencode($type) . '/' . (int) $document['id'];
?>
<section class="card form-card" aria-labelledby="convert-heading">
    <div class="card-header"><div><h2 id="convert-heading">Conversione guidata</h2><p><?= $conversionPreviewEnabled
        ? 'Scegli quante unità convertire. Prima di creare la bozza potrai rivedere il riepilogo.'
        : 'Puoi convertire quantità parziali: Luna conserva la catena e controlla i residui.' ?></p></div></div>
    <form method="post" action="<?= View::e($conversionPath . ($conversionPreviewEnabled ? '/convert-preview' : '/convert')) ?>">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <div class="form-grid">
            <label class="field"><span id="convert-destination-label">Destinazione</span><select name="target_type" aria-labelledby="convert-destination-label" required><?php foreach ($conversionTargets as $target): ?>
                <option value="<?= View::e($target) ?>"><?= View::e($targetSlugs[$target]['label'] ?? $target) ?></option>
            <?php endforeach; ?></select></label>
            <label class="field"><span>Data documento</span><input type="date" name="document_date" value="<?= date('Y-m-d') ?>" required></label>
            <label class="field"><span>Magazzino</span><select name="warehouse_id"><option value="">Mantieni quello di origine</option>
                <?php foreach ($warehouses as $warehouse): ?><option value="<?= (int) $warehouse['id'] ?>"><?= View::e($warehouse['code'] . ' · ' . $warehouse['name']) ?></option><?php endforeach; ?>
            </select></label>
        </div>
        <div class="table-wrap luna-table-region" tabindex="0" role="region" aria-label="Righe da convertire"><table>
            <thead><tr><th scope="col">Riga</th><th scope="col">Quantità origine</th><th scope="col">Già convertita</th><th scope="col">Quantità da convertire</th></tr></thead>
            <tbody><?php foreach ($lines as $line): $remaining = max(0, round((float) $line['quantity'] - (float) ($line['converted_quantity'] ?? 0), 4)); ?>
                <tr><td><?= View::e($line['description']) ?></td><td><?= View::e($line['quantity']) ?></td><td><?= View::e($line['converted_quantity'] ?? 0) ?></td>
                <td><input type="number" aria-label="Quantità da convertire, riga <?= (int) $line['line_number'] ?>" name="quantities[<?= (int) $line['id'] ?>]"
                    value="<?= View::e(number_format($remaining, 4, '.', '')) ?>" min="0" max="<?= View::e(number_format($remaining, 4, '.', '')) ?>" step="0.0001"></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <div class="form-actions"><button class="button primary" type="submit"><?= $conversionPreviewEnabled ? 'Rivedi conversione' : 'Crea documento collegato' ?></button></div>
    </form>
</section>
