<?php use Luna\Core\View; ?>
<section class="card">
    <div class="card-header"><h2>Catena documentale</h2></div>
    <div class="table-wrap luna-table-region" tabindex="0" role="region" aria-label="Documenti collegati">
        <table><thead><tr><th scope="col">Direzione</th><th scope="col">Tipo</th><th scope="col">Numero</th><th scope="col">Data</th></tr></thead>
        <tbody><?php foreach (['Origine' => [$incomingLinks,'source_document_id'], 'Destinazione' => [$outgoingLinks,'target_document_id']] as $directionLabel => [$links, $idField]): ?>
            <?php foreach ($links as $linked): $kind = $targetSlugs[$linked['document_type']] ?? []; ?>
                <tr><td><?= View::e($directionLabel) ?></td><td><?= View::e($kind['label'] ?? $linked['document_type']) ?></td>
                <td class="primary-cell"><?php if (!empty($kind['readable'])): ?>
                    <a href="/documents/<?= View::e($kind['slug']) ?>/<?= (int) $linked[$idField] ?>"><?= View::e($linked['number']) ?></a>
                <?php else: ?><?= View::e($linked['number']) ?><?php endif; ?></td><td><?= View::date($linked['document_date']) ?></td></tr>
            <?php endforeach; ?>
        <?php endforeach; ?></tbody></table>
    </div>
</section>
