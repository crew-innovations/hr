<?php /** Employee guide as a PDF. @var array $g */ ?><!doctype html>
<html><head><meta charset="utf-8"><title>How to use Crew</title>
<style>
    @page { margin: 22mm 18mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #1f2a44; line-height: 1.45; }
    .top { border-bottom: 3px solid #2553c7; padding-bottom: 8px; margin-bottom: 14px; }
    .top h1 { font-size: 20pt; margin: 0; color: #152a4d; }
    .top p { margin: 3px 0 0; color: #5b6478; }
    h2 { font-size: 12.5pt; color: #152a4d; margin: 16px 0 6px; page-break-after: avoid; }
    ul, ol { margin: 4px 0 6px 18px; padding: 0; }
    li { margin-bottom: 3px; }
    .g-rules { width: 100%; margin: 6px 0 8px; display: table; table-layout: fixed; border-spacing: 6px 0; }
    .g-rules div { display: table-cell; border: 1px solid #d9dfeb; border-radius: 6px; padding: 6px 8px; vertical-align: top; }
    .g-note { margin: 6px 0 0; font-size: 9.5pt; }
    .g-rules b { display: block; font-size: 13pt; color: #2553c7; }
    .g-rules span { font-size: 8.5pt; color: #5b6478; }
    .g-table { width: 100%; border-collapse: collapse; margin: 6px 0 4px; font-size: 9.5pt; page-break-inside: avoid; }
    .g-table th { background: #eef2f8; text-align: left; padding: 5px 7px; border: 1px solid #d9dfeb; }
    .g-table td { padding: 5px 7px; border: 1px solid #d9dfeb; vertical-align: top; }
    .foot { margin-top: 18px; font-size: 8.5pt; color: #8a93a6; border-top: 1px solid #d9dfeb; padding-top: 6px; }
</style></head>
<body>
    <div class="top"><h1>How to use Crew</h1><p><?= e($g['company']) ?> — employee guide · <?= e($g['url']) ?></p></div>
    <?= \App\Core\View::partial('help/_content', ['g' => $g]) ?>
    <div class="foot">Questions? Ask HR. This guide follows the office settings of <?= e(date('d M Y')) ?>.</div>
</body></html>
