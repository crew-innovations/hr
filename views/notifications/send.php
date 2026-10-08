<?php /** @var list<array> $employees */ ?>
<div class="page-head"><div><h1>Send message</h1><p>Send a direct notification to one employee or everyone. They get it in the app and as a phone alert; you can also send it by email.</p></div></div>

<div class="card"><form method="post" action="<?= e(url('/notifications/send')) ?>" class="card-body">
    <?= csrf_field() ?>
    <div class="field"><label for="n_target">Send to</label>
        <select id="n_target" name="target">
            <option value="all">Everyone (all active employees)</option>
            <?php foreach ($employees as $emp): ?>
                <option value="<?= (int) $emp['id'] ?>"><?= e($emp['full_name']) ?><?= $emp['employee_code'] ? ' (' . e($emp['employee_code']) . ')' : '' ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (!$employees): ?><div class="help">No employees have an app login yet.</div><?php endif; ?>
    </div>
    <div class="field"><label for="n_title">Title</label><input type="text" id="n_title" name="title" required maxlength="120" placeholder="e.g. Please mark your attendance"></div>
    <div class="field"><label for="n_message">Message</label><textarea id="n_message" name="message" rows="4" required maxlength="1000" placeholder="Write the message here…"></textarea></div>
    <label class="check"><input type="checkbox" name="email" value="1"> Also send it by email</label>
    <div class="mt-2"><button class="btn btn-primary" type="submit"><?= icon('send', 'icon icon-sm') ?> Send message</button></div>
</form></div>
