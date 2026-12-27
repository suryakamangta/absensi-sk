<?php
/**
 * Plugin Name: SK Hari Raya
 * Description: Kartu ucapan hari raya otomatis di halaman depan. Jadwal & gambar diambil dari /absensi-sk/raya.php.
 * Version: 1.0
 * Pasang: wp-content/mu-plugins/sk-hari-raya.php (langsung aktif, tidak perlu diaktifkan). Hapus file ini untuk mematikan.
 */
if (!defined('ABSPATH')) exit;
add_action('wp_footer', function () {
    if (!is_front_page()) return;
    // Dirender di browser supaya jadwal tetap tepat walau halaman di-cache. ?raya=natal = pratinjau.
    ?>
<style>
#sk-raya{position:relative;z-index:3;box-sizing:border-box;font-family:inherit}
#sk-raya *{box-sizing:border-box}
#sk-raya .k{display:block;width:100%;padding:0;margin:0;border:0;background:none;border-radius:14px;overflow:hidden;cursor:pointer;box-shadow:0 18px 44px rgba(0,0,0,.42),0 0 0 1px rgba(255,255,255,.22)}
#sk-raya .k:focus-visible,#sk-raya-d :focus-visible{outline:3px solid #E31B4F;outline-offset:3px}
#sk-raya svg,#sk-raya-d svg{display:block;width:100%;height:auto}
#sk-raya.hero{position:absolute;right:max(24px,calc((100% - 1200px)/2));bottom:clamp(40px,9vh,110px)}
#sk-raya.alur{padding:24px 20px 0;max-width:640px;margin:0 auto}
#sk-raya.alur .k{box-shadow:0 10px 28px rgba(15,42,74,.2)}
#sk-raya-d{border:0;padding:0;background:none;width:min(94vw,1000px,calc(82vh*1.418));max-width:none;overflow:visible;margin:auto}
#sk-raya-d::backdrop{background:rgba(6,14,28,.82)}
#sk-raya-d svg{border-radius:14px}
#sk-raya-d .a{display:flex;justify-content:center;gap:10px;margin-top:14px}
#sk-raya-d .a a,#sk-raya-d .a button{font:600 15px/1 inherit;font-family:inherit;padding:13px 20px;border-radius:99px;border:0;cursor:pointer;text-decoration:none;background:#E31B4F;color:#fff}
#sk-raya-d .a button{background:#fff;color:#13294B}
</style>
<script>
(function(){
  var B='/absensi-sk/', q=(new URLSearchParams(location.search).get('raya')||'').replace(/[^a-z]/g,''), en=/^en/i.test(document.documentElement.lang), par=(q?'lihat='+q+'&':'')+(en?'bhs=en':'');
  fetch(B+'raya.php?'+par+'&t='+Date.now(),{cache:'no-store'}).then(function(r){return r.json()}).then(function(r){
    if(!r||!r.aktif) return;
    var e=function(s){return String(s).replace(/[&<>"']/g,function(c){return '&#'+c.charCodeAt(0)+';'})};
    var gelap=r.tinta!=='#FFFFFF', src=B+'hari-raya/'+(en?'en/':'')+String(r.tema).replace(/[^a-z]/g,'')+'.jpg?v=2';
    var tt=function(s,y,z){ if(!s) return ''; var a='font-size="'+z+'" font-weight="700" font-family="inherit">'+e(s)+'</text>'; return '<text x="54.8" y="'+(y+1.8)+'" fill="'+(gelap?'#fff':'#000')+'" opacity=".6" '+a+'<text x="54" y="'+y+'" fill="'+e(r.tinta)+'" '+a; };
    var im=new Image(); im.onload=pasang; im.src=src;
    var svg='<svg viewBox="0 0 800 564" role="img" aria-label="'+e(r.judul+'. '+r.isi)+'"><image href="'+src+'" width="800" height="564"/>'+tt(r.besar,r.kecil?512:526,26)+tt(r.kecil,537,17)+'</svg>';
    function pasang(){
      var isi=document.querySelector('.entry-content'), hero=isi&&isi.firstElementChild; if(!hero) return;
      while(hero&&/^(STYLE|SCRIPT|LINK)$/.test(hero.tagName)) hero=hero.nextElementSibling;
      if(!hero) return;
      var w=document.createElement('div'); w.id='sk-raya'; w.innerHTML='<button type="button" class="k" title="'+(en?'View greeting card':'Lihat kartu ucapan')+'">'+svg+'</button>';
      var d=document.createElement('dialog'); d.id='sk-raya-d'; d.setAttribute('aria-label',r.judul);
      d.innerHTML=svg+'<div class="a"><a href="'+B+'raya.php?pdf=1&'+par+'" target="_blank" rel="noopener">'+(en?'Download card (PDF)':'Unduh kartu (PDF)')+'</a><button type="button">'+(en?'Close':'Tutup')+'</button></div>';
      document.body.appendChild(d);
      w.firstChild.onclick=function(){ d.showModal(); };
      d.querySelector('button').onclick=function(){ d.close(); };
      d.onclick=function(ev){ if(ev.target===d) d.close(); };
      // Layar lebar: di sisi kanan hero, selama tidak menutupi tulisan. Selain itu: tepat di bawah hero.
      function atur(){
        if(getComputedStyle(hero).position==='static') hero.style.position='relative';
        if(w.parentNode!==hero) hero.appendChild(w);
        w.className='hero';
        for(var i=0;i<4&&innerWidth>=1100;i++){ w.style.width=(440-i*35)+'px'; if(muat()) return; }
        w.style.width=''; w.className='alur'; hero.after(w);
      }
      function muat(){
        var k=w.getBoundingClientRect(), rg=document.createRange(), ok=k.top>=hero.getBoundingClientRect().top+90;
        hero.querySelectorAll('h1,h2,p,a').forEach(function(t){ rg.selectNodeContents(t);
          [].forEach.call(rg.getClientRects(),function(c){ if(c.width&&c.right>k.left-16&&c.left<k.right+16&&c.bottom>k.top-16&&c.top<k.bottom+16) ok=false; }); });
        return ok;
      }
      atur(); var tm; addEventListener('resize',function(){ clearTimeout(tm); tm=setTimeout(atur,150); });
      if(document.fonts&&document.fonts.ready) document.fonts.ready.then(atur);
    }
  }).catch(function(){});
})();
</script>
<?php
}, 99);
