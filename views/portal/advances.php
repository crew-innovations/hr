<div class="page-head"><div><h1>My salary advances</h1></div></div>
<div class="card">
    <?php if (!$advances): ?><?= \App\Core\View::partial('partials/empty', ['icon' => 'coins', 'title' => 'No advances', 'text' => 'You have no salary advances.']) ?><?php else: ?>
    <table class="table"><thead><tr><th>Date</th><th class="num">Advance</th><th class="num">Settled</th><th class="num">Remaining</th><th class="num">Next deduction</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($advances as $a): ?><tr><td><?= format_date($a['advance_date']) ?></td><td class="num"><?= e(money($a['amount'])) ?></td><td class="num"><?= e(money($a['settled'])) ?></td><td class="num strong"><?= e(money($a['remaining'])) ?></td><td class="num"><?= (float) $a['next_settlement'] > 0 ? e(money($a['next_settlement'])) : '—' ?></td><td><?= status_badge($a['status']) ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
</div>
