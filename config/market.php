<?php
declare(strict_types=1);
// 遊戲設定：公司、新聞標題。公司與新聞都是虛構的。
return [
    'sectors' => ['tech' => '科技', 'energy' => '能源', 'consumer' => '消費', 'mobility' => '移動', 'finance' => '金融'],
    // shares：股數，決定市值和掛單厚度；volatility_pct：波動大小（100 是平均）；about：公司介紹，以及推算財報用的數字
    'companies' => [
        'RCAI' => ['name' => '右鍵AI', 'sector' => 'tech', 'initial_price_cents' => 12500, 'shares' => 500000000, 'volatility_pct' => 115, 'beta_pct' => 150, 'trait' => '緊跟大盤',
            'about' => ['tagline' => '做 AI 助理的公司。在電腦上按右鍵，就能叫 AI 幫你寫信、改報告。', 'founded' => 2019, 'city' => '台北', 'employees' => 1240, 'products' => ['個人月租' => 58, '企業方案' => 30, '廣告' => 12],
            'price_to_sales' => 6.5, 'margin_pct' => 22, 'growth_pct' => 38, 'gross_pct' => 68, 'debt_pct' => 35, 'assets_to_sales' => 1.6, 'payout_pct' => 20]],
        'YZAI' => ['name' => '元智AI', 'sector' => 'tech', 'initial_price_cents' => 8600, 'shares' => 160000000, 'volatility_pct' => 135, 'beta_pct' => 110, 'trait' => '活潑成長',
            'about' => ['tagline' => '做教學 AI 的公司。幫學生解題，也幫老師改作業。', 'founded' => 2020, 'city' => '桃園', 'employees' => 430, 'products' => ['學校授權' => 55, '個人月租' => 30, '線上教材' => 15],
            'price_to_sales' => 8, 'margin_pct' => 14, 'growth_pct' => 62, 'gross_pct' => 60, 'debt_pct' => 30, 'assets_to_sales' => 2, 'payout_pct' => 0]],
        'SUN' => ['name' => '日曜能源', 'sector' => 'energy', 'initial_price_cents' => 6400, 'shares' => 45000000, 'volatility_pct' => 140, 'beta_pct' => 90, 'trait' => '活潑題材',
            'about' => ['tagline' => '在屋頂和魚塭蓋太陽能板，把電賣給工廠和電力公司。', 'founded' => 2012, 'city' => '台南', 'employees' => 860, 'products' => ['賣電' => 64, '蓋太陽能板' => 28, '維修' => 8],
            'price_to_sales' => 1.9, 'margin_pct' => 9, 'growth_pct' => 18, 'gross_pct' => 31, 'debt_pct' => 58, 'assets_to_sales' => 3.2, 'payout_pct' => 45]],
        'GRID' => ['name' => '綠川電力', 'sector' => 'energy', 'initial_price_cents' => 4200, 'shares' => 90000000, 'volatility_pct' => 60, 'beta_pct' => 50, 'trait' => '牛皮防守',
            'about' => ['tagline' => '蓋電網和大型電池。電太多時存起來，不夠時放出來。', 'founded' => 2008, 'city' => '台中', 'employees' => 1120, 'products' => ['大型電池' => 45, '電網工程' => 40, '充電站' => 15],
            'price_to_sales' => 1.4, 'margin_pct' => 8, 'growth_pct' => 12, 'gross_pct' => 24, 'debt_pct' => 55, 'assets_to_sales' => 2.2, 'payout_pct' => 50]],
        'MORI' => ['name' => '日月光生活', 'ticker' => 'ASE', 'sector' => 'consumer', 'initial_price_cents' => 9800, 'shares' => 100000000, 'volatility_pct' => 55, 'beta_pct' => 65, 'trait' => '牛皮防守',
            'about' => ['tagline' => '科技人下班最常逛的生活百貨與園區商場，從日用品到宵夜補給一站包辦。', 'founded' => 1984, 'city' => '高雄', 'employees' => 3900, 'products' => ['園區生活百貨' => 45, '居家用品' => 40, '線上商城' => 15],
            'price_to_sales' => 0.9, 'margin_pct' => 6, 'growth_pct' => 6, 'gross_pct' => 36, 'debt_pct' => 48, 'assets_to_sales' => 0.9, 'payout_pct' => 60]],
        'TASTE' => ['name' => '櫻島麻衣', 'ticker' => 'MAI', 'sector' => 'consumer', 'initial_price_cents' => 5600, 'shares' => 30000000, 'volatility_pct' => 175, 'beta_pct' => 45, 'trait' => '獨立愛動',
            'about' => ['tagline' => '人氣學姊概念股。影劇、代言與周邊每推出必秒殺，在粉絲圈擁有極高話題與凝聚力。', 'founded' => 2018, 'city' => '藤澤', 'employees' => 1202, 'products' => ['影劇與寫真' => 52, '周邊商品' => 30, '品牌代言' => 18],
            'price_to_sales' => 0.8, 'margin_pct' => 6.5, 'growth_pct' => 4, 'gross_pct' => 28, 'debt_pct' => 45, 'assets_to_sales' => 0.9, 'payout_pct' => 70]],
        'APEX' => ['name' => '原神汽車', 'ticker' => 'GEN', 'sector' => 'mobility', 'initial_price_cents' => 11200, 'shares' => 260000000, 'volatility_pct' => 105, 'beta_pct' => 135, 'trait' => '緊跟大盤',
            'about' => ['tagline' => '啟動！主打提瓦特美學電動車與車機系統，每次大版本改版都掀起一波交車熱潮。', 'founded' => 2020, 'city' => '蒙德', 'employees' => 7600, 'products' => ['提瓦特電動車' => 52, '車機訂閱方案' => 27, '改裝塗裝' => 21],
            'price_to_sales' => 0.7, 'margin_pct' => 5.5, 'growth_pct' => 3, 'gross_pct' => 17, 'debt_pct' => 60, 'assets_to_sales' => 1.1, 'payout_pct' => 40]],
        'VOLT' => ['name' => '牧之原翔子', 'ticker' => 'SHKO', 'sector' => 'mobility', 'initial_price_cents' => 7800, 'shares' => 25000000, 'volatility_pct' => 195, 'beta_pct' => 35, 'trait' => '超愛動飆股',
            'about' => ['tagline' => '時空系話題股。劇情反轉跟波動一樣大，市場情緒一來就劇烈震盪，深受冒險派玩家青睞。', 'founded' => 2019, 'city' => '江之島', 'employees' => 410, 'products' => ['劇場版票房' => 55, '模型與周邊' => 30, '聯名企劃' => 15],
            'price_to_sales' => 1.6, 'margin_pct' => -12, 'growth_pct' => 45, 'gross_pct' => 9, 'debt_pct' => 52, 'assets_to_sales' => 2.4, 'payout_pct' => 0]],
        'BANK' => ['name' => 'T1金融', 'ticker' => 'T1', 'sector' => 'finance', 'initial_price_cents' => 6800, 'shares' => 650000000, 'volatility_pct' => 50, 'beta_pct' => 60, 'trait' => '超穩權值',
            'about' => ['tagline' => '五冠王朝等級的大型金融巨頭。關鍵時刻從不手軟，靠穩健獲利與龐大市值坐鎮權值龍頭。', 'founded' => 2004, 'city' => '首爾', 'employees' => 5200, 'products' => ['冠軍基金' => 55, '企業放款' => 28, '聯名卡與手續費' => 17],
            'price_to_sales' => 2.4, 'margin_pct' => 26, 'growth_pct' => 5, 'debt_pct' => 92, 'assets_to_sales' => 13, 'payout_pct' => 50]],
        'NEXO' => ['name' => '潮汐大盤ETF', 'ticker' => 'ETF9', 'etf' => true, 'sector' => 'finance', 'initial_price_cents' => 9200, 'shares' => 240000000, 'volatility_pct' => 75, 'beta_pct' => 100, 'trait' => '追蹤九股大盤',
            'about' => ['tagline' => '追蹤全市場其他九檔個股的市值加權大盤 ETF。買進一檔就能一次分散投資全部九家公司，走勢緊貼九檔成分股整體漲跌。', 'founded' => 2026, 'city' => '台北', 'employees' => 9, 'products' => ['科技權值（右鍵AI／元智AI）' => 39, '金融與移動（T1／原神汽車／翔子）' => 47, '能源與生活（日月光／麻衣／日曜／綠川）' => 14],
            'price_to_sales' => 1.9, 'margin_pct' => 17, 'growth_pct' => 8, 'debt_pct' => 90, 'assets_to_sales' => 16, 'payout_pct' => 45]],
    ],
    // 對手連動已停用，避免新聞發布後出現無風險配對套利。
    'rivals' => [],
    // 新聞標題：依對象（大盤／產業／公司）、方向、強度挑選，標題越聳動影響越大；{pct} 的數字也跟著強度變大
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
