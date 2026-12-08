<?php
declare(strict_types=1);
return [
    'sectors' => ['tech' => '科技', 'energy' => '能源', 'consumer' => '消費', 'mobility' => '移動', 'finance' => '金融'],
    // Company profile (2026-12-04, after Tim's per-stock liquidity/volatility): 'shares' is the fictional number of
    // issued shares (market cap = shares x price, the weight in the TIDE index and how deep the market maker quotes);
    // 'volatility_pct' scales the stock's sentiment and trend noise (100 = market average).
    'companies' => [
        'RCAI' => ['name' => '右鍵AI', 'sector' => 'tech', 'initial_price_cents' => 12500, 'shares' => 260000000, 'volatility_pct' => 120],
        'YZAI' => ['name' => '元智AI', 'sector' => 'tech', 'initial_price_cents' => 8600, 'shares' => 180000000, 'volatility_pct' => 130],
        'SUN' => ['name' => '日曜能源', 'sector' => 'energy', 'initial_price_cents' => 6400, 'shares' => 90000000, 'volatility_pct' => 140],
        'GRID' => ['name' => '綠川電力', 'sector' => 'energy', 'initial_price_cents' => 4200, 'shares' => 120000000, 'volatility_pct' => 90],
        'MORI' => ['name' => '森日生活', 'sector' => 'consumer', 'initial_price_cents' => 9800, 'shares' => 110000000, 'volatility_pct' => 85],
        'TASTE' => ['name' => '味境食品', 'sector' => 'consumer', 'initial_price_cents' => 5600, 'shares' => 70000000, 'volatility_pct' => 110],
        'APEX' => ['name' => '峰岳汽車', 'sector' => 'mobility', 'initial_price_cents' => 11200, 'shares' => 200000000, 'volatility_pct' => 100],
        'VOLT' => ['name' => '伏特動力', 'sector' => 'mobility', 'initial_price_cents' => 7800, 'shares' => 60000000, 'volatility_pct' => 150],
        'BANK' => ['name' => '安信金融', 'sector' => 'finance', 'initial_price_cents' => 6800, 'shares' => 350000000, 'volatility_pct' => 70],
        'NEXO' => ['name' => '新程金控', 'sector' => 'finance', 'initial_price_cents' => 9200, 'shares' => 220000000, 'volatility_pct' => 75],
    ],
    // Old symbol => new symbol; bin/setup.php moves existing data once (SymbolRename).
    'renamed_symbols' => ['NOVA' => 'RCAI', 'CHIP' => 'YZAI'],
    // Fictional gameplay rule: company-specific news has an opposite 50% rival effect.
    'rivals' => [
        'RCAI' => ['symbol' => 'YZAI', 'ratio_bps' => 5000],
        'YZAI' => ['symbol' => 'RCAI', 'ratio_bps' => 5000],
        'SUN' => ['symbol' => 'GRID', 'ratio_bps' => 5000],
        'GRID' => ['symbol' => 'SUN', 'ratio_bps' => 5000],
        'MORI' => ['symbol' => 'TASTE', 'ratio_bps' => 5000],
        'TASTE' => ['symbol' => 'MORI', 'ratio_bps' => 5000],
        'APEX' => ['symbol' => 'VOLT', 'ratio_bps' => 5000],
        'VOLT' => ['symbol' => 'APEX', 'ratio_bps' => 5000],
        'BANK' => ['symbol' => 'NEXO', 'ratio_bps' => 5000],
        'NEXO' => ['symbol' => 'BANK', 'ratio_bps' => 5000],
    ],
    // Event rule version 4: headlines are chosen by scope, sentiment and strength, so a big headline means a big
    // impact. {target} is the sector/company name, {pct} a number scaled to the strength (low 1-4, medium 5-15,
    // high 16-40). All companies, institutions and numbers are fictional.
    'templates' => [
        'market' => [
            'positive' => [
                'low' => ['模擬景氣調查小幅回升，信心指數上升 {pct} 點', '虛構央行維持利率不變，市場資金面略為寬鬆', '模擬就業數據略優於預期，消費意願溫和回升', '虛構出口訂單年增 {pct}%，市場氣氛轉佳'],
                'medium' => ['模擬出口數據年增 {pct}%，景氣復甦力道增強', '虛構政府推出產業補助方案，企業投資預期增加', '模擬央行意外降息一碼，資金回流股市', '虛構國際資金連續淨匯入，市場追價意願升溫'],
                'high' => ['虛構大型振興方案通過，規模達國內生產毛額的 {pct}%', '模擬全球貿易協定簽署，主要關稅大幅下調', '虛構央行宣布大規模寬鬆，市場全面上攻', '模擬景氣指標創下新高，外資大舉買超'],
            ],
            'negative' => [
                'low' => ['模擬消費者信心指數小幅下滑 {pct} 點', '虛構公債殖利率微幅走高，市場觀望氣氛轉濃', '模擬製造業指數略低於預期，投資人轉趨保守', '虛構國際股市小幅回檔，資金短線觀望'],
                'medium' => ['模擬出口數據年減 {pct}%，市場擔憂景氣放緩', '虛構央行意外升息一碼，企業資金成本上升', '模擬通膨數據高於預期，市場預期緊縮延長', '虛構國際資金連續淨匯出，市場賣壓增加'],
                'high' => ['虛構金融機構爆發流動性危機，市場恐慌性賣壓湧現', '模擬貿易衝突升溫，主要市場加徵 {pct}% 關稅', '虛構景氣指標驟降，市場擔憂衰退來臨', '模擬地緣政治風險升高，外資大舉賣超'],
            ],
            'neutral' => ['模擬市場等待新一輪經濟數據公布', '虛構市場交易時段調整，基本面評估不變', '模擬央行會議紀要公布，政策方向符合預期', '虛構市場成交量持平，投資人靜待財報季'],
        ],
        'sector' => [
            'positive' => [
                'low' => ['{target}產業月營收年增 {pct}%，略優於預期', '{target}產業原料價格小幅回落，成本壓力減輕', '{target}產業展會詢問度提升，業者看好下季需求', '{target}產業庫存調整接近尾聲，出貨逐步回溫'],
                'medium' => ['{target}產業訂單增加 {pct}%，業者上修全年展望', '{target}產業新應用需求成長，主要業者擴增產能', '{target}產業獲政策補助，相關投資計畫加速', '{target}產業報價調漲 {pct}%，業者毛利改善'],
                'high' => ['{target}產業迎來大型標案，需求預估倍增', '{target}產業出現關鍵技術突破，市場重新評價成長性', '{target}產業供不應求，報價大漲 {pct}%', '{target}產業獲納入國家重點計畫，長期需求大增'],
            ],
            'negative' => [
                'low' => ['{target}產業月營收年減 {pct}%，略低於預期', '{target}產業運輸成本小幅上升', '{target}產業展會買氣平淡，業者保守看待下季', '{target}產業庫存天數拉長，出貨略為放緩'],
                'medium' => ['{target}產業訂單減少 {pct}%，業者下修全年展望', '{target}產業原料成本上升 {pct}%，獲利空間承壓', '{target}產業運輸受阻，交貨進度面臨延誤', '{target}產業新法規上路，業者合規支出增加'],
                'high' => ['{target}產業爆發價格戰，主要業者報價下殺 {pct}%', '{target}產業主要出口市場祭出進口限制', '{target}產業需求急凍，多家業者宣布減產', '{target}產業關鍵原料斷供，生產大受影響'],
            ],
            'neutral' => ['{target}產業發布例行統計，需求預估維持不變', '{target}產業展會開幕，暫無重大訂單消息', '{target}產業公會改選，政策方向延續', '{target}產業公布季度報告，與市場預期相符'],
        ],
        'company' => [
            'positive' => [
                'low' => ['{target}月營收年增 {pct}%，表現穩健', '{target}取得小型合作訂單', '{target}獲研究機構小幅調升評等', '{target}完成製程改善，成本略為下降'],
                'medium' => ['{target}季營收年增 {pct}%，優於市場預期', '{target}新產品試賣熱銷，追加生產計畫', '{target}取得重要客戶長期合約', '{target}宣布買回庫藏股，金額占股本 {pct}%'],
                'high' => ['{target}獲國際大廠大單，預估年營收成長 {pct}%', '{target}關鍵新品通過認證，搶進新市場', '{target}宣布併購同業，市占率大幅提升', '{target}財測大幅上修，獲利倍增'],
            ],
            'negative' => [
                'low' => ['{target}月營收年減 {pct}%，略低於預期', '{target}部分產品延遲交貨', '{target}遭研究機構小幅調降評等', '{target}主管異動，市場觀望'],
                'medium' => ['{target}季營收年減 {pct}%，不如市場預期', '{target}下修銷售預估，需求表現疲弱', '{target}設備維修停工，短期產出減少', '{target}主要客戶縮減訂單 {pct}%'],
                'high' => ['{target}爆發產品瑕疵，宣布全面召回', '{target}痛失最大客戶，營收恐減少 {pct}%', '{target}財測大幅下修，由盈轉虧', '{target}遭主管機關調查，部分業務暫停'],
            ],
            'neutral' => ['{target}公布例行營運公告，年度展望維持不變', '{target}宣布內部組織調整，營運不受影響', '{target}召開法說會，營運展望與先前一致', '{target}董事會例行改選，經營團隊不變'],
        ],
    ],
];
