<?php
declare(strict_types=1);
foreach (['Config', 'Http', 'LegalInfo', 'Seo', 'PageParts', 'NecromundaPage'] as $file) {
    require_once dirname(__DIR__) . "/src/{$file}.php";
}

WarCreator\NecromundaPage::show('2017');
