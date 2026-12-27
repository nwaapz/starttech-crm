<?php
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>WhatsApp Share Links</title>
  <style>
    *{box-sizing:border-box}body{margin:0;font-family:Tahoma,Arial,sans-serif;background:#f4f6fa;color:#172033}
    header{height:64px;background:#fff;border-bottom:1px solid #dde3ef;display:flex;align-items:center;justify-content:space-between;padding:0 24px}
    header h1{margin:0;font-size:20px}main{max-width:1180px;margin:24px auto;padding:0 16px}
    .toolbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px}
    button,.button{border:0;border-radius:9px;padding:10px 14px;background:#1f5eff;color:#fff;cursor:pointer;text-decoration:none;font-family:inherit}
    .secondary{background:#fff;color:#344054;border:1px solid #dde3ef}.danger{background:#dc3545}
    .card{background:#fff;border:1px solid #dde3ef;border-radius:14px;padding:18px;margin-bottom:14px}
    .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px}
    .share-card img{width:100%;height:180px;object-fit:cover;border-radius:10px}.share-card h3{margin:12px 0 6px}
    .share-card p{margin:0 0 10px;color:#667085}.url{direction:ltr;text-align:left;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;background:#f8fafc;border-radius:8px;padding:8px;font-size:12px}
    .actions{display:flex;gap:8px;margin-top:12px}.actions>*{flex:1}.status{display:inline-block;padding:4px 8px;border-radius:999px;font-size:12px;background:#fee2e2;color:#b42318}.status.active{background:#dcfae6;color:#087443}
    .modal{display:none;position:fixed;inset:0;background:rgba(18,24,40,.55);z-index:1000;padding:24px;overflow:auto}.modal.open{display:block}
    .panel{max-width:760px;margin:20px auto;background:#fff;border-radius:16px;padding:22px}.row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
    label{display:block;font-weight:700;font-size:13px;margin:10px 0 6px}input,textarea{width:100%;border:1px solid #dde3ef;border-radius:8px;padding:10px;font-family:inherit}
    textarea{min-height:82px}.preview{width:100%;max-height:260px;object-fit:contain;border:1px solid #dde3ef;border-radius:10px;margin-top:10px}.hidden{display:none}.error{color:#b42318;margin:10px 0}
    .login{max-width:420px;margin:12vh auto}.check{display:flex;align-items:center;gap:8px}.check input{width:auto}
  </style>
</head>
<body>
  <header><h1>WhatsApp Share Links</h1><a href="/crm/">بازگشت به داشبورد</a></header>
  <main>
    <section id="login" class="card login">
      <h2>ورود مدیر</h2>
      <label>نام کاربری</label><input id="username" autocomplete="username">
      <label>رمز عبور</label><input id="password" type="password" autocomplete="current-password">
      <div id="loginError" class="error"></div><button id="loginButton" style="width:100%">ورود</button>
    </section>
    <section id="app" class="hidden">
      <div class="toolbar"><strong id="count">0 لینک</strong><button id="createButton">+ Create New Share Link</button></div>
      <div id="list" class="grid"></div>
    </section>
  </main>
  <div id="modal" class="modal"><form id="form" class="panel">
    <h2 id="modalTitle">Create Share Link</h2><input id="itemId" type="hidden">
    <label>Image (JPG, JPEG, PNG or WebP)</label><input id="image" type="file" accept="image/jpeg,image/png,image/webp">
    <img id="imagePreview" class="preview hidden" alt="Image preview">
    <div class="row"><div><label>Title</label><input id="title" maxlength="100" required></div><div><label>URL slug</label><input id="slug" maxlength="160"></div></div>
    <label>Description</label><textarea id="description" maxlength="300"></textarea>
    <label class="check"><input id="isActive" type="checkbox" checked> Active</label>
    <div id="formError" class="error"></div>
    <div class="actions"><button type="button" id="cancelButton" class="secondary">Cancel</button><button type="submit">Save</button></div>
    <div id="savedResult" class="card hidden"></div>
  </form></div>
  <script>
    const apiBase='/crm/api';let token=sessionStorage.getItem('crm_share_links_token')||'';const $=id=>document.getElementById(id);
    async function api(path,options={}){
      const opts={...options,headers:{...(options.headers||{})}};if(token)opts.headers.Authorization='Bearer '+token;
      const res=await fetch(apiBase+path,opts),ct=res.headers.get('content-type')||'',data=ct.includes('json')?await res.json():{error:await res.text()};
      if(!res.ok)throw new Error(data.error||data.message||('HTTP '+res.status));return data;
    }
    async function login(){try{const d=await api('/auth/login',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({username:$('username').value.trim(),password:$('password').value})});token=d.token;sessionStorage.setItem('crm_share_links_token',token);$('login').classList.add('hidden');$('app').classList.remove('hidden');await load()}catch(e){$('loginError').textContent=e.message}}
    function slugify(s){return s.toLowerCase().trim().replace(/[^\w\u0600-\u06ff]+/g,'-').replace(/^-|-$/g,'').slice(0,160)}
    const esc=s=>{const d=document.createElement('div');d.textContent=s||'';return d.innerHTML};
    async function load(){const d=await api('/share-links'),items=d.items||[];$('count').textContent=items.length+' لینک';$('list').innerHTML=items.map(i=>`<article class="share-card card"><img src="${esc(i.imageUrl)}" alt="${esc(i.title)}"><h3>${esc(i.title)}</h3><p>${esc(i.description)}</p><span class="status ${i.isActive?'active':''}">${i.isActive?'فعال':'غیرفعال'}</span><div class="url">${esc(i.url)}</div><div class="actions"><button class="secondary" data-copy="${esc(i.url)}">Copy Link</button><button class="secondary" data-edit="${i.id}">Edit</button><button class="danger" data-delete="${i.id}">Delete</button></div></article>`).join('')}
    function openModal(i=null){$('modal').classList.add('open');$('modalTitle').textContent=i?'Edit Share Link':'Create Share Link';$('itemId').value=i?i.id:'';$('title').value=i?i.title:'';$('slug').value=i?i.slug:'';$('description').value=i?i.description:'';$('isActive').checked=i?i.isActive:true;$('formError').textContent='';$('savedResult').classList.add('hidden');if(i){$('imagePreview').src=i.imageUrl;$('imagePreview').classList.remove('hidden')}else{$('imagePreview').classList.add('hidden')};$('image').value=''}
    $('loginButton').onclick=login;$('password').onkeydown=e=>{if(e.key==='Enter')login()};$('createButton').onclick=()=>openModal();$('cancelButton').onclick=()=>$('modal').classList.remove('open');
    $('title').oninput=()=>{if(!$('slug').dataset.manual)$('slug').value=slugify($('title').value)};$('slug').oninput=()=>{$('slug').dataset.manual='1'};
    $('image').onchange=()=>{const f=$('image').files[0];if(f){$('imagePreview').src=URL.createObjectURL(f);$('imagePreview').classList.remove('hidden')}};
    $('form').onsubmit=async e=>{e.preventDefault();const id=$('itemId').value;if(!id&&!$('image').files[0]){$('formError').textContent='Image is required';return}const f=new FormData();f.set('title',$('title').value.trim());f.set('description',$('description').value.trim());f.set('slug',$('slug').value.trim());f.set('isActive',$('isActive').checked?'1':'0');if($('image').files[0])f.set('image',$('image').files[0]);try{const d=await api(id?'/share-links/'+id:'/share-links',{method:'POST',body:f}),i=d.item;await load();const r=$('savedResult');r.innerHTML=`<strong>Generated public URL</strong><div class="url">${esc(i.url)}</div><div class="actions"><button type="button" class="secondary" id="copySaved">Copy Link</button><a class="button" target="_blank" href="https://wa.me/?text=${encodeURIComponent(i.url)}">Open WhatsApp</a></div>`;r.classList.remove('hidden');$('copySaved').onclick=()=>navigator.clipboard.writeText(i.url)}catch(e){$('formError').textContent=e.message}};
    $('list').onclick=async e=>{const c=e.target.closest('[data-copy]');if(c){await navigator.clipboard.writeText(c.dataset.copy);c.textContent='Copied';setTimeout(()=>c.textContent='Copy Link',1200);return}const ed=e.target.closest('[data-edit]');if(ed){const d=await api('/share-links'),i=(d.items||[]).find(x=>x.id===Number(ed.dataset.edit));openModal(i);return}const de=e.target.closest('[data-delete]');if(de&&confirm('Delete this share link?')){await api('/share-links/'+de.dataset.delete,{method:'DELETE'});await load()}};
    if(token){$('login').classList.add('hidden');$('app').classList.remove('hidden');load()}
  </script>
</body>
</html>
