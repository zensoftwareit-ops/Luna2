<?php
use Luna\Core\View;
?>
<div class="form-grid">
    <label class="field"><span>Targa *</span><input name="plate" maxlength="24" required value="<?= View::e($item['plate'] ?? '') ?>"></label>
    <label class="field"><span>Telaio / VIN</span><input name="vin" maxlength="32" value="<?= View::e($item['vin'] ?? '') ?>"></label>
    <label class="field"><span>Marca *</span><input name="make" maxlength="80" required value="<?= View::e($item['make'] ?? '') ?>"></label>
    <label class="field"><span>Modello *</span><input name="model" maxlength="100" required value="<?= View::e($item['model'] ?? '') ?>"></label>
    <label class="field"><span>Immatricolazione<?= !empty($ocrFields) ? ' (AAAA-MM-GG)' : '' ?></span><input name="registration_date" type="<?= !empty($ocrFields) ? 'text' : 'date' ?>" value="<?= View::e($item['registration_date'] ?? '') ?>"></label>
    <label class="field"><span>Chilometraggio (km)</span><input name="odometer_km" inputmode="numeric" maxlength="8" value="<?= View::e($item['odometer_km'] ?? '') ?>"></label>
</div>
