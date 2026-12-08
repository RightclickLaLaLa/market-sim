<?php
declare(strict_types=1);
return [
    'sectors' => ['tech' => '科技', 'energy' => '能源', 'consumer' => '消費', 'mobility' => '移動', 'finance' => '金融'],
    // Company profile (2026-12-04, after Tim's per-stock liquidity/volatility): 'shares' is the fictional number of
    // issued shares (market cap = shares x price, the weight in the TIDE index and how deep the market maker quotes);
    // 'volatility_pct' scales the stock's sentiment and trend noise (100 = market average).
    // 'about' (2026-12-08): what the company does and the few numbers its made-up statements are worked out from (CompanyFundamentals).
    'companies' => [
        'RCAI' => ['name' => '右鍵AI', 'sector' => 'tech', 'initial_price_cents' => 12500, 'shares' => 260000000, 'volatility_pct' => 120,
            'about' => ['tagline' => '做 AI 助理的公司。在電腦上按右鍵，就能叫 AI 幫你寫信、改報告。', 'founded' => 2019, 'city' => '台北', 'employees' => 1240, 'products' => ['個人月租' => 58, '企業方案' => 30, '廣告' => 12],
            'price_to_sales' => 6.5, 'margin_pct' => 22, 'growth_pct' => 38, 'gross_pct' => 68, 'debt_pct' => 35, 'assets_to_sales' => 1.6, 'payout_pct' => 20]],
        'YZAI' => ['name' => '元智AI', 'sector' => 'tech', 'initial_price_cents' => 8600, 'shares' => 180000000, 'volatility_pct' => 130,
            'about' => ['tagline' => '做教學 AI 的公司。幫學生解題，也幫老師改作業。', 'founded' => 2020, 'city' => '桃園', 'employees' => 430, 'products' => ['學校授權' => 55, '個人月租' => 30, '線上教材' => 15],
            'price_to_sales' => 8, 'margin_pct' => 14, 'growth_pct' => 62, 'gross_pct' => 60, 'debt_pct' => 30, 'assets_to_sales' => 2, 'payout_pct' => 0]],
        'SUN' => ['name' => '日曜能源', 'sector' => 'energy', 'initial_price_cents' => 6400, 'shares' => 90000000, 'volatility_pct' => 140,
            'about' => ['tagline' => '在屋頂和魚塭蓋太陽能板，把電賣給工廠和電力公司。', 'founded' => 2012, 'city' => '台南', 'employees' => 860, 'products' => ['賣電' => 64, '蓋太陽能板' => 28, '維修' => 8],
            'price_to_sales' => 1.9, 'margin_pct' => 9, 'growth_pct' => 18, 'gross_pct' => 31, 'debt_pct' => 58, 'assets_to_sales' => 3.2, 'payout_pct' => 45]],
        'GRID' => ['name' => '綠川電力', 'sector' => 'energy', 'initial_price_cents' => 4200, 'shares' => 120000000, 'volatility_pct' => 90,
            'about' => ['tagline' => '蓋電網和大型電池。電太多時存起來，不夠時放出來。', 'founded' => 2008, 'city' => '台中', 'employees' => 1120, 'products' => ['大型電池' => 45, '電網工程' => 40, '充電站' => 15],
            'price_to_sales' => 1.4, 'margin_pct' => 8, 'growth_pct' => 12, 'gross_pct' => 24, 'debt_pct' => 55, 'assets_to_sales' => 2.2, 'payout_pct' => 50]],
        'MORI' => ['name' => '森日生活', 'sector' => 'consumer', 'initial_price_cents' => 9800, 'shares' => 110000000, 'volatility_pct' => 85,
            'about' => ['tagline' => '賣家具和日用品的連鎖店，全台有 86 家。', 'founded' => 2005, 'city' => '台北', 'employees' => 3900, 'products' => ['日用品' => 45, '家具' => 40, '網路商店' => 15],
            'price_to_sales' => 0.9, 'margin_pct' => 6, 'growth_pct' => 6, 'gross_pct' => 36, 'debt_pct' => 48, 'assets_to_sales' => 0.9, 'payout_pct' => 60]],
        'TASTE' => ['name' => '味境食品', 'sector' => 'consumer', 'initial_price_cents' => 5600, 'shares' => 70000000, 'volatility_pct' => 110,
            'about' => ['tagline' => '做泡麵、冷凍水餃和瓶裝茶，超商和超市都買得到。', 'founded' => 1988, 'city' => '高雄', 'employees' => 2100, 'products' => ['泡麵' => 48, '冷凍食品' => 32, '飲料' => 20],
            'price_to_sales' => 0.8, 'margin_pct' => 6.5, 'growth_pct' => 4, 'gross_pct' => 28, 'debt_pct' => 45, 'assets_to_sales' => 0.9, 'payout_pct' => 70]],
        'APEX' => ['name' => '峰岳汽車', 'sector' => 'mobility', 'initial_price_cents' => 11200, 'shares' => 200000000, 'volatility_pct' => 100,
            'about' => ['tagline' => '做休旅車和貨車，也幫其他車廠代工。', 'founded' => 1996, 'city' => '苗栗', 'employees' => 7600, 'products' => ['休旅車' => 52, '貨車' => 27, '代工' => 21],
            'price_to_sales' => 0.7, 'margin_pct' => 5.5, 'growth_pct' => 3, 'gross_pct' => 17, 'debt_pct' => 60, 'assets_to_sales' => 1.1, 'payout_pct' => 40]],
        'VOLT' => ['name' => '伏特動力', 'sector' => 'mobility', 'initial_price_cents' => 7800, 'shares' => 60000000, 'volatility_pct' => 150,
            'about' => ['tagline' => '做電動機車和換電站。還在花錢蓋站，目前沒有賺錢。', 'founded' => 2017, 'city' => '桃園', 'employees' => 980, 'products' => ['電動機車' => 71, '換電月租' => 24, '零件' => 5],
            'price_to_sales' => 1.6, 'margin_pct' => -12, 'growth_pct' => 45, 'gross_pct' => 9, 'debt_pct' => 52, 'assets_to_sales' => 2.4, 'payout_pct' => 0]],
        'BANK' => ['name' => '安信金融', 'sector' => 'finance', 'initial_price_cents' => 6800, 'shares' => 350000000, 'volatility_pct' => 70,
            'about' => ['tagline' => '銀行。收存款、放房貸，也發信用卡。', 'founded' => 1975, 'city' => '台北', 'employees' => 5200, 'products' => ['放款利息' => 61, '信用卡' => 22, '手續費' => 17],
            'price_to_sales' => 2.4, 'margin_pct' => 26, 'growth_pct' => 5, 'debt_pct' => 92, 'assets_to_sales' => 13, 'payout_pct' => 50]],
        'NEXO' => ['name' => '新程金控', 'sector' => 'finance', 'initial_price_cents' => 9200, 'shares' => 220000000, 'volatility_pct' => 75,
            'about' => ['tagline' => '賣保險和基金，旗下還有一家網路銀行。', 'founded' => 2001, 'city' => '台北', 'employees' => 4300, 'products' => ['保險' => 58, '基金' => 26, '網路銀行' => 16],
            'price_to_sales' => 1.9, 'margin_pct' => 17, 'growth_pct' => 8, 'debt_pct' => 90, 'assets_to_sales' => 16, 'payout_pct' => 45]],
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
    // Headlines for people who never traded: plain words, and nothing that does not fit a bank as well as a food maker.
    // Their number per kind matters (template_id counts them), their text does not.
    'templates' => [
        'market' => [
            'positive' => [
                'low' => ['民眾對景氣更有信心，指數上升 {pct} 點', '央行宣布利率不變，市場鬆一口氣', '找到工作的人變多，大家更願意花錢', '國外訂單比去年多 {pct}%'],
                'medium' => ['出口比去年多 {pct}%，景氣正在變好', '政府宣布補助企業，投資變多', '央行意外降息，資金流進股市', '國外資金連續多天買進'],
                'high' => ['政府通過大型振興方案，每人都能領到錢', '各國談成貿易協定，關稅大降 {pct}%', '央行大放送，市場資金滿滿', '景氣指標創新高，外資大買'],
            ],
            'negative' => [
                'low' => ['民眾對景氣的信心下滑 {pct} 點', '物價小漲，大家花錢變保守', '工廠接到的訂單比預期少', '國外股市小跌，投資人先觀望'],
                'medium' => ['出口比去年少 {pct}%，景氣可能變差', '央行意外升息，企業借錢變貴', '物價漲太快，大家擔心繼續升息', '國外資金連續多天賣出'],
                'high' => ['大型銀行傳出倒閉危機，市場恐慌', '貿易戰開打，關稅調高 {pct}%', '景氣指標大跌，大家擔心衰退', '國際局勢緊張，外資大賣'],
            ],
            'neutral' => ['大家都在等新的經濟數據', '今天市場很安靜', '央行公布會議紀錄，沒有意外', '投資人等著看各公司的成績單'],
        ],
        'sector' => [
            'positive' => [
                'low' => ['{target}業上個月生意多了 {pct}%', '{target}業的成本下降了一點', '{target}業的展覽人潮變多', '{target}業的客人慢慢回來了'],
                'medium' => ['{target}業的訂單增加 {pct}%', '{target}業出現新需求，各家忙著徵人', '{target}業拿到政府補助', '{target}業調漲價格 {pct}%，賺得更多'],
                'high' => ['{target}業迎來超大標案，需求倍增', '{target}業出現重大突破，前景看好', '{target}業供不應求，價格大漲 {pct}%', '{target}業被列為國家重點產業'],
            ],
            'negative' => [
                'low' => ['{target}業上個月生意少了 {pct}%', '{target}業的成本增加了一點', '{target}業的展覽冷冷清清', '{target}業的客人變少了'],
                'medium' => ['{target}業的訂單減少 {pct}%', '{target}業的成本上升 {pct}%，賺得更少', '{target}業大缺人手，服務變慢', '{target}業要遵守新法規，花費變多'],
                'high' => ['{target}業爆發價格戰，價格砍了 {pct}%', '{target}業在國外被限制營業', '{target}業需求急凍，多家公司裁員', '{target}業傳出大規模資料外洩'],
            ],
            'neutral' => ['{target}業公布例行統計，沒有變化', '{target}業的年度展覽開幕', '{target}業公會選出新會長', '{target}業的季度報告和預期一樣'],
        ],
        'company' => [
            'positive' => [
                'low' => ['{target}上個月生意多了 {pct}%', '{target}談成一個小型合作', '{target}被專家推薦', '{target}找到省錢的方法，成本下降'],
                'medium' => ['{target}這個月生意大好，多了 {pct}%', '{target}的新產品熱賣，加碼推出', '{target}和重要客戶簽下長期合約', '{target}宣布花大錢買回自己的股票'],
                'high' => ['{target}拿下國際大單，生意可望多 {pct}%', '{target}的新產品大受歡迎，搶進海外', '{target}宣布買下同行，規模大增', '{target}宣布今年獲利會翻倍'],
            ],
            'negative' => [
                'low' => ['{target}上個月生意少了 {pct}%', '{target}有一批訂單延遲交貨', '{target}被專家看衰', '{target}的主管突然離職'],
                'medium' => ['{target}這個月生意不好，少了 {pct}%', '{target}承認今年會賣得比預期少', '{target}系統大當機，停擺半天', '{target}的大客戶砍了 {pct}% 訂單'],
                'high' => ['{target}的產品出包，宣布全面退費', '{target}失去最大客戶，生意恐少 {pct}%', '{target}宣布今年獲利會大減', '{target}被政府調查，部分業務暫停'],
            ],
            'neutral' => ['{target}發布例行公告，一切照舊', '{target}內部調整組織', '{target}舉辦說明會，內容沒有新意', '{target}董事會改選，成員不變'],
        ],
    ],
];
