<?php /** @var list<array> $items */ ?>
<div class="page-head"><div><h1>Announcements</h1><p>Post a notice to employees. They get a phone notification and see it on their app home and Notices page.</p></div></div>

<div class="card mb-2"><form method="post" action="<?= e(url('/announcements')) ?>" class="card-body">
    <?= csrf_field() ?>
    <div class="field"><label for="a_title">Title</label><input type="text" id="a_title" name="title" required maxlength="190" value="<?= e(old('title')) ?>" class="<?= has_error('title') ?>" placeholder="e.g. Office closed on Friday"><?= error_for('title') ?></div>
    <div class="field"><label for="a_body">Message</label><textarea id="a_body" name="body" rows="4" required maxlength="5000" class="<?= has_error('body') ?>" placeholder="Write the full notice here…"><?= e(old('body')) ?></textarea><?= error_for('body') ?></div>
    <div class="form-grid">
        <div class="field"><label for="a_audience">Who sees it</label><select id="a_audience" name="audience">
            <option value="all">Everyone</option><option value="office">Office staff only</option><option value="remote">Remote workers only</option>
        </select></div>
        <div class="field"><label for="a_expires">Hide after <span class="label-hint">(optional)</span></label><input type="date" id="a_expires" name="expires_at" min="<?= e(date('Y-m-d')) ?>" value="<?= e(old('expires_at')) ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="pinned" value="1"> Pin to the top</label>
    <label class="check"><input type="checkbox" name="silent" value="1"> Post quietly (no phone notification)</label>
    <div class="mt-2"><button class="btn btn-primary" type="submit"><?= icon('send', 'icon icon-sm') ?> Post announcement</button></div>
</form></div>

<div class="card">
    <?php if (!$items): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'bell', 'title' => 'No announcements yet', 'text' => 'Post one above and your team sees it in the app right away.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Title</th><th>Audience</th><th>Posted</th><th>Hide after</th><th>By</th><th></th></tr></thead>
        <tbody><?php foreach ($items as $a): ?>
            <tr>
                <td><b><?= e($a['title']) ?></b><?= $a['pinned'] ? ' <span class="badge badge-amber">Pinned</span>' : '' ?><div class="small muted"><?= e(mb_strimwidth(trim($a['body']), 0, 90, '…')) ?></div></td>
                <td><?= e(['all' => 'Everyone', 'office' => 'Office', 'remote' => 'Remote'][$a['audience']] ?? $a['audience']) ?></td>
                <td class="nowrap small"><?= e(format_datetime($a['published_at'])) ?></td>
                <td class="small"><?= $a['expires_at'] ? e(format_date($a['expires_at'], 'd M Y')) : '—' ?></td>
                <td class="small muted"><?= e($a['author'] ?? '') ?></td>
                <td class="actions nowrap">
                    <form method="post" action="<?= e(url('/announcements/' . $a['id'] . '/pin')) ?>"><?= csrf_field() ?><button class="btn btn-xs" type="submit"><?= $a['pinned'] ? 'Unpin' : 'Pin' ?></button></form>
                    <form method="post" action="<?= e(url('/announcements/' . $a['id'] . '/delete')) ?>" data-confirm="Remove this announcement?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Delete</button></form>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
