const fs=require('fs');for(const p of ['public/index.php','public/game.js','public/game.css'])fs.writeFileSync(p,fs.readFileSync(p,'utf8').replace(/^\uFEFF/,''));
