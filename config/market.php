<?php
declare(strict_types=1);
return [
    'sectors' => ['tech' => '科技', 'energy' => '能源', 'consumer' => '消費', 'mobility' => '移動', 'finance' => '金融'],
    'companies' => [
        'NOVA' => ['name' => '星河科技', 'sector' => 'tech', 'initial_price_cents' => 12500],
        'CHIP' => ['name' => '晶禾電子', 'sector' => 'tech', 'initial_price_cents' => 8600],
        'SUN' => ['name' => '日曜能源', 'sector' => 'energy', 'initial_price_cents' => 6400],
        'GRID' => ['name' => '綠川電力', 'sector' => 'energy', 'initial_price_cents' => 4200],
        'MORI' => ['name' => '森日生活', 'sector' => 'consumer', 'initial_price_cents' => 9800],
        'TASTE' => ['name' => '味境食品', 'sector' => 'consumer', 'initial_price_cents' => 5600],
        'APEX' => ['name' => '峰岳汽車', 'sector' => 'mobility', 'initial_price_cents' => 11200],
        'VOLT' => ['name' => '伏特動力', 'sector' => 'mobility', 'initial_price_cents' => 7800],
        'BANK' => ['name' => '安信金融', 'sector' => 'finance', 'initial_price_cents' => 6800],
        'NEXO' => ['name' => '新程金控', 'sector' => 'finance', 'initial_price_cents' => 9200],
    ],
    // Fictional gameplay rule: company-specific news has an opposite 50% rival effect.
    'rivals' => [
        'NOVA' => ['symbol' => 'CHIP', 'ratio_bps' => 5000],
        'CHIP' => ['symbol' => 'NOVA', 'ratio_bps' => 5000],
        'SUN' => ['symbol' => 'GRID', 'ratio_bps' => 5000],
        'GRID' => ['symbol' => 'SUN', 'ratio_bps' => 5000],
        'MORI' => ['symbol' => 'TASTE', 'ratio_bps' => 5000],
        'TASTE' => ['symbol' => 'MORI', 'ratio_bps' => 5000],
        'APEX' => ['symbol' => 'VOLT', 'ratio_bps' => 5000],
        'VOLT' => ['symbol' => 'APEX', 'ratio_bps' => 5000],
        'BANK' => ['symbol' => 'NEXO', 'ratio_bps' => 5000],
        'NEXO' => ['symbol' => 'BANK', 'ratio_bps' => 5000],
    ],
    'templates' => [
        'market' => [
            'positive' => ['模擬景氣調查回升，市場投資意願增加', '虛構市場資金流入，企業融資環境改善', '模擬消費信心上升，市場需求預期轉強'],
            'negative' => ['模擬市場風險偏好下降，投資人轉趨保守', '虛構市場融資成本上升，企業擴張承壓', '模擬景氣調查下滑，市場需求預期轉弱'],
            'neutral' => ['模擬市場等待新一輪經濟數據公布', '虛構市場交易時段調整，基本面評估不變'],
        ],
        'sector' => [
            'positive' => ['{target}產業訂單增加，業者上修需求展望', '{target}產業供應改善，成本壓力減輕', '{target}產業新應用需求成長，業者擴增產能'],
            'negative' => ['{target}產業運輸受阻，交貨進度面臨延誤', '{target}產業原料成本上升，獲利空間承壓', '{target}產業訂單放緩，庫存去化時間拉長'],
            'neutral' => ['{target}產業發布例行統計，需求預估維持不變', '{target}產業展會開幕，暫無重大訂單消息'],
        ],
        'company' => [
            'positive' => ['{target}取得新合作訂單，營運展望轉佳', '{target}新產品試賣優於預期，追加生產計畫', '{target}完成製程改善，營運成本降低'],
            'negative' => ['{target}產品交付延誤，短期營運承壓', '{target}下修銷售預估，需求表現不如預期', '{target}設備維修停工，短期產出減少'],
            'neutral' => ['{target}公布例行營運公告，年度展望維持不變', '{target}宣布內部組織調整，現階段營運不受影響'],
        ],
    ],
];
