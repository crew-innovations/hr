<?php /** @var array $g @var bool $staff */ ?>
<div class="<?= $staff ? '' : 'guide-app' ?>">
    <div class="guide-head">
        <div><h1>How to use Crew</h1><p class="muted">Your daily guide at <?= e($g['company']) ?>: signing in, leave, payslips and more.</p></div>
        <a class="btn btn-primary" href="<?= e(url('/guide/pdf')) ?>"><?= icon('download', 'icon icon-sm') ?> Download PDF</a>
    </div>
    <?php if ($staff): ?><div class="alert alert-info"><?= icon('info') ?><div>This is what employees see under <b>account menu → How to use Crew</b>. Share the PDF on WhatsApp or print it for new joiners. Times and rules are taken from your settings.</div></div><?php endif; ?>
    <div class="card card-body guide"><?= \App\Core\View::partial('help/_content', ['g' => $g]) ?></div>
</div>
