<?php
/**
 * Admin-Seite "Uebersetzungen": Sprachen, Schluesselabdeckung, fehlende
 * Schluessel/Pluralformen, Platzhalterpruefung und Datums-/Pluralregeln.
 * Wird von admin.php im Abschnitt section=sprachen eingebunden.
 */
$audit = lang_audit();
?>
<div class="card">
    <h3 class="u-margin-top-0">&#127760; <?= e(L('langadmin.heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('langadmin.intro')) ?></p>
    <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim"><?= e(L('langadmin.base_fallback')) ?></p>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= e(L('langadmin.col_language')) ?></th>
                    <th><?= e(L('langadmin.col_code')) ?></th>
                    <th><?= e(L('langadmin.col_keys')) ?></th>
                    <th><?= e(L('langadmin.col_missing')) ?></th>
                    <th><?= e(L('langadmin.col_issues')) ?></th>
                    <th><?= e(L('langadmin.col_date')) ?></th>
                    <th><?= e(L('langadmin.col_plural')) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($audit['languages'] as $code => $meta):
                $flag = lang_flag_file($code);
                $missingCount = count($meta['missing']) + count($meta['extra']) + count($meta['empty'])
                    + count($meta['placeholder_issues']) + count($meta['missing_plurals']);
                $dict = lang_dict($code);
                $pluralOne = str_replace('%s', '1', (string)($dict['list.count.one'] ?? ''));
                $pluralTwo = str_replace('%s', '2', (string)($dict['list.count.other'] ?? ''));
                $pluralLabel = $meta['plural_rule'] === 'fr'
                    ? L('langadmin.plural_fr') : L('langadmin.plural_one_other');
            ?>
                <tr>
                    <td>
                        <?php if ($flag !== ''): ?>
                            <img src="assets/img/flags/<?= e($flag) ?>" width="24" height="16" alt="" decoding="async"
                                 class="u-border-1px-solid-rgba-0-0-0-25 u-border-radius-2px">
                        <?php endif; ?>
                        <strong><?= e($meta['name']) ?></strong>
                    </td>
                    <td><span class="mono"><?= e($code) ?></span></td>
                    <td><?= (int)$meta['keys'] ?> / <?= (int)$audit['base_count'] ?></td>
                    <td>
                        <?php if ($meta['ok']): ?>
                            <span class="stat-pill stat-ok"><?= e(L('langadmin.all_ok')) ?></span>
                        <?php else: ?>
                            <span class="stat-pill stat-bad"><?= (int)$missingCount ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($meta['placeholder_issues']): ?>
                            <span class="stat-pill stat-warn"><?= count($meta['placeholder_issues']) ?></span>
                        <?php else: ?>
                            <span class="stat-pill stat-ok">0</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($meta['date_format']) ?></td>
                    <td>
                        <?= e($pluralLabel) ?>
                        <?php if ($pluralOne !== '' || $pluralTwo !== ''): ?>
                            <br><span class="u-font-size-12px u-color-text-dim"><?= e(L('langadmin.plural_example', $pluralOne . ' / ' . $pluralTwo)) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="u-margin-10px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('langadmin.plural_note')) ?></p>
    <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('langadmin.missing_hint')) ?></p>
</div>

<?php foreach ($audit['languages'] as $code => $meta):
    if ($meta['ok']) {
        continue;
    }
?>
    <div class="card">
        <h3 class="u-margin-top-0"><?= e($meta['name']) ?> <span class="mono u-color-text-dim">(<?= e($code) ?>)</span></h3>
        <?php if ($meta['missing']): ?>
            <p class="u-margin-0-0-4px u-font-size-13px"><strong><?= e(L('langadmin.missing_keys', $meta['name'])) ?>:</strong></p>
            <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim">
                <?php foreach (array_slice($meta['missing'], 0, 100) as $k): ?><code><?= e($k) ?></code> <?php endforeach; ?>
                <?php if (count($meta['missing']) > 100): ?>… (+<?= count($meta['missing']) - 100 ?>)<?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if ($meta['extra']): ?>
            <p class="u-margin-0-0-4px u-font-size-13px"><strong>Extra:</strong></p>
            <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim">
                <?php foreach (array_slice($meta['extra'], 0, 100) as $k): ?><code><?= e($k) ?></code> <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if ($meta['empty']): ?>
            <p class="u-margin-0-0-4px u-font-size-13px"><strong>Leer:</strong></p>
            <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim">
                <?php foreach (array_slice($meta['empty'], 0, 100) as $k): ?><code><?= e($k) ?></code> <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if ($meta['placeholder_issues']): ?>
            <p class="u-margin-0-0-4px u-font-size-13px"><strong><?= e(L('langadmin.placeholder_issues', $meta['name'])) ?>:</strong></p>
            <ul class="u-margin-0-0-10px u-font-size-12px u-color-text-dim">
                <?php foreach (array_slice($meta['placeholder_issues'], 0, 100, true) as $k => $issue): ?>
                    <li><code><?= e((string)$k) ?></code>
                        (<?= e(L('col.id')) ?>: <?= e(implode(' ', (array)($issue['expected'] ?? []))) ?>
                        / <?= e(implode(' ', (array)($issue['actual'] ?? []))) ?>)</li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($meta['missing_plurals']): ?>
            <p class="u-margin-0-0-4px u-font-size-13px"><strong><?= e(L('langadmin.missing_plurals', $meta['name'])) ?>:</strong></p>
            <p class="u-margin-0-0-8px u-font-size-12px u-color-text-dim">
                <?php foreach ($meta['missing_plurals'] as $k): ?><code><?= e($k) ?></code> <?php endforeach; ?>
            </p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
