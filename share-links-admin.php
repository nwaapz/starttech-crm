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
    :root{--primary:#1f5eff;--border:#dde3ef;--muted:#667085;--bg:#f4f6fa}
    *{box-sizing:border-box}body{margin:0;font-family:Tahoma,Arial,sans-serif;background:var(--bg);color:#172033}
    .topbar{height:64px;background:#fff;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;padding:0 24px}
    .topbar h1{margin:0;font-size:20px}.topbar a{color:var(--muted);text-decoration:none}
    .wrap{max-width:1180px;margin:24px auto;padding:0 16px}.toolbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px}
    button,.button{border:0;border-radius:9px;padding:10px 14px;background:var(--primary);color:#fff;cursor:pointer;text-decoration:none;font-family:inherit}
    button.secondary{background:#fff;color:#344054;border:1px solid var(--border)}button.danger{background:#dc3545}
    .card{background:#fff;border:1px solid var(--border);border-radius:14px;padding:18px;margin-bottom:14px}
    .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px}
    .share-card img{width:100%;height:180px;object-fit:cover;border-radius:10px;background:#eef1f6}.share-card h3{margin:12px 0 6px;font-size:17px}
    .share-card p{margin:0 0 10px;color:var(--muted);min-height:44px}.url{direction:ltr;text-align:left;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;background:#f8fafc;border-radius:8px;padding:8px;font-size:12px}
    .actions{display:flex;gap:8px;margin-top:12px}.actions>*{flex:1}.status{display:inline-block;padding:4px 8px;border-radius:999px;font-size:12px;background:#fee2e2;color:#b42318}.status.active{background:#dcfae6;color:#087443}
    .modal{display:none;position:fixed;inset:0;background:rgba(18,24,40,.55);z-index:1000;padding:24px;overflow:auto}.modal.open{display:block}
    .panel{max-width:760px;margin:20px auto;background:#fff;border-radius:16px;padding:22px}.row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
    label{display:block;font-weight:700;font-size:13px;margin:10px 0 6px}input[type=text],input[type=password],input[type=file],textarea{width:100%;border:1px solid var(--border);border-radius:8px;padding:10px;font-family:inherit}
    textarea{min-height:82px;resize:vertical}.preview-image{width:100%;max-height:260px;object-fit:contain;border:1px solid var(--border);border-radius:10px;margin-top:10px;background:#f8fafc}
    .login{max-width:420px;margin:12vh auto}.error{color:#b42318;margin:10px 0}.hidden{display:none}.check{display:flex;align-items:center;gap:8px;margin-top:14px}.check input{width:auto}
    @media(max-width:650px){.row{grid-template-columns:1fr}.topbar{padding:0 12px}.wrap{padding:0 10px}.toolbar{align-items:flex-start}.actions{flex-wrap:wrap}}
  </style>
</head>
<body>
  <header class="topbar">
    <h1>WhatsApp Share Links</h1>
    <a href="/crm/">بازگشت به داشبورد</a>
  </header>

  <main class="wrap">
    <section id="login" class="card login">
      <h2>ورود مدیر</h2>
      <label for="username">نام کاربری</label><input id="username" type="text" autocomplete="username">
      <label for="password">رمز عبور</label><input id="password" type="password" autocomplete="current-password">
      <div id="loginError" class="error"></div>
      <button id="loginButton" style="width:100%">ورود</button>
    </section>

    <section id="app" class="hidden">
      <div class="toolbar">
        <strong id="count">0 لینک</strong>
        <button id="createButton">+ Create New Share Link</button>
      </div>
      <div id="list" class="grid"></div>
    </section>
  </main>

  <div id="modal" class="modal" role="dialog" aria-modal="true">
    <form id="form" class="panel">
      <h2 id="modalTitle">Create Share Link</h2>
      <input id="itemId" type="hidden">
      <label for="image">Image (JPG, JPEG, PNG or WebP)</label>
      <input id="image" type="file" accept="image/jpeg,image/png,image/webp">
      <img id="imagePreview" class="preview-image hidden" alt="Image preview">
      <div class="row">
        <div><label for="title">Title</label><input id="title" type="text" maxlength="100" required></div>
        <div><label for="slug">URL slug</label><input id="slug" type="text" maxlength="160"></div>
      </div>
      <label for="description">Description</label><textarea id="description" maxlength="300"></textarea>
      <label class="check"><input id="isActive" type="checkbox" checked> Active</label>
      <div id="formError" class="error"></div>
      <div class="actions" style="justify-content:flex-end">
        <button type="button" id="cancelButton" class="secondary">Cancel</button>
        <button type="submit" id="saveButton">Save</button>
      </div>
      <div id="savedResult" class="card hidden"></div>
    </form>
  </div>

  <script>
    const apiBase='/crm/api';
    let token=sessionStorage.getItem('crm_share_links_token')||'';
    const $=id=>document.getElementById(id);

    async function api(path, options={}){
      const opts={...options,headers:{...(options.headers||{})}};
      if(token) opts.headers.Authorization='Bearer '+token;
      const res=await fetch(apiBase+path,opts);
      const ct=res.headers.get('content-type')||'';
      const data=ct.includes('application/json')?await res.json():{error:await res.text()};
      if(!res.ok) throw new Error(data.error||data.message||('HTTP '+res.status));
      return data;
    }

    async function login(){
      $('loginError').textContent='';
      try{
        const data=await api('/auth/login',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({username:$('username').value.trim(),password:$('password').value})});
        token=data.token; sessionStorage.setItem('crm_share_links_token',token);
        $('login').classList.add('hidden'); $('app').classList.remove('hidden'); await load();
      }catch(e){ $('loginError').textContent=e.message; }
    }

    function slugify(text){
      return text.toLowerCase().trim().replace(/[^\w\u0600-\u06ff]+/g,'-').replace(/^-|-$/g,'').slice(0,160);
    }

    function escapeHtml(value){
      const div=document.createElement('div'); div.textContent=String(value||''); return div.innerHTML;
    }

    async function load(){
      try{
        const data=await api('/share-links');
        const items=data.items||[]; $('count').textContent=items.length+' لینک';
        $('list').innerHTML=items.map(item=>`
          <article class="share-card card">
            <img src="${escapeHtml(item.imageUrl)}" alt="${escapeHtml(item.title)}">
            <h3>${escapeHtml(item.title)}</h3>
            <p>${escapeHtml(item.description)}</p>
            <span class="status ${item.isActive?'active':''}">${item.isActive?'فعال':'غیرفعال'}</span>
            <div class="url">${escapeHtml(item.url)}</div>
            <div class="actions">
              <button class="secondary" data-copy="${escapeHtml(item.url)}">Copy Link</button>
              <button class="secondary" data-edit="${item.id}">Edit</button>
              <button class="danger" data-delete="${item.id}">Delete</button>
            </div>
          </article>`).join('');
      }catch(e){
        if(e.message.includes('401')||e.message.includes('credentials')){ sessionStorage.removeItem('crm_share_links_token'); location.reload(); }
      }
    }

    function openModal(item=null){
      $('modal').classList.add('open'); $('modalTitle').textContent=item?'Edit Share Link':'Create Share Link';
      $('itemId').value=item?item.id:'';
      $('title').value=item?item.title:''; $('slug').value=item?item.slug:'';
      $('description').value=item?item.description:''; $('isActive').checked=item?item.isActive:true;
      $('formError').textContent=''; $('savedResult').classList.add('hidden');
      if(item){ $('imagePreview').src=item.imageUrl; $('imagePreview').classList.remove('hidden'); } else { $('imagePreview').classList.add('hidden'); }
      $('image').value='';
    }
    function closeModal(){ $('modal').classList.remove('open'); }

    $('loginButton').onclick=login;
    $('password').onkeydown=e=>{if(e.key==='Enter')login()};
    $('createButton').onclick=()=>openModal();
    $('cancelButton').onclick=closeModal;
    $('title').oninput=()=>{ if(!$('slug').dataset.manual) $('slug').value=slugify($('title').value); };
    $('slug').oninput=()=>{$('slug').dataset.manual='1'};

    $('image').onchange=()=>{
      const file=$('image').files[0]; if(!file)return;
      $('imagePreview').src=URL.createObjectURL(file); $('imagePreview').classList.remove('hidden');
    };

    $('form').onsubmit=async e=>{
      e.preventDefault(); $('formError').textContent='';
      const id=$('itemId').value;
      if(!id&&!$('image').files[0]){ $('formError').textContent='Image is required'; return; }
      const form=new FormData();
      form.set('title',$('title').value.trim()); form.set('description',$('description').value.trim());
      form.set('slug',$('slug').value.trim()); form.set('isActive',$('isActive').checked?'1':'0');
      if($('image').files[0]) form.set('image',$('image').files[0]);
      try{
        const data=await api(id?'/share-links/'+id:'/share-links',{method:'POST',body:form});
        const item=data.item;
        await load();
        const result=$('savedResult');
        result.innerHTML=`<strong>Generated public URL</strong><div class="url">${escapeHtml(item.url)}</div>
          <div class="actions"><button type="button" id="copySaved" class="secondary">Copy Link</button>
          <a class="button" target="_blank" href="https://wa.me/?text=${encodeURIComponent(item.url)}">Open WhatsApp</a></div>
          <div style="margin-top:12px"><img src="${escapeHtml(item.imageUrl)}" style="width:100%;max-height:220px;object-fit:cover;border-radius:10px"></div>`;
        result.classList.remove('hidden'); $('copySaved').onclick=()=>navigator.clipboard.writeText(item.url);
      }catch(err){ $('formError').textContent=err.message; }
    };

    $('list').onclick=async e=>{
      const copy=e.target.closest('[data-copy]');
      if(copy){await navigator.clipboard.writeText(copy.dataset.copy);copy.textContent='Copied';setTimeout(()=>copy.textContent='Copy Link',1200);return}
      const edit=e.target.closest('[data-edit]');
      if(edit){
        const data=await api('/share-links'); const item=(data.items||[]).find(x=>x.id===Number(edit.dataset.edit));
        openModal(item); return;
      }
      const del=e.target.closest('[data-delete]');
      if(del&&confirm('Delete this share link?')){
        await api('/share-links/'+del.dataset.delete,{method:'DELETE'}); await load();
      }
    };

    if(token) { $('login').classList.add('hidden'); $('app').classList.remove('hidden'); load(); }
  </script>
</body>
</html>
