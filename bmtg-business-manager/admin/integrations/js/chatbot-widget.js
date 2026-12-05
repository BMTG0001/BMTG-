(function(){
  if (typeof BMTGChatbot === 'undefined') return;
  const UI = Object.assign({
    headerBg:'#075e54', headerAccent:'#128c7e', chatBg:'#ece5dd', incomingBg:'#ffffff', outgoingBg:'#d9fdd3',
    accent:'#25d366', textColor:'#111b21', mutedColor:'#667781', tickColor:'#53bdeb', surfaceBg:'#f0f2f5',
    headerTitle:'BM Travel Group', headerTagline:'Concierge · bmtravelgroup.com', launcherLabel:'Chat with us', iconUrl:'',
    fontFamily:'inherit', fontSize:'14.5', headlineSize:'15', taglineSize:'12', timestampSize:'11',
    buttonBg:'#128c7e', buttonText:'#ffffff', buttonFontSize:'13', buttonRadius:'18'
  }, BMTGChatbot.ui || {});
  function el(tag,cls,text){const e=document.createElement(tag); if(cls)e.className=cls; if(text!=null)e.textContent=text; return e;}
  function svg(pathD, viewBox){const s=document.createElementNS('http://www.w3.org/2000/svg','svg'); s.setAttribute('viewBox', viewBox||'0 0 24 24'); s.setAttribute('aria-hidden','true'); const p=document.createElementNS('http://www.w3.org/2000/svg','path'); p.setAttribute('d',pathD); s.appendChild(p); return s;}
  const ICONS={
    chat:'M4 4h16v12H5.17L4 17.17V4m0-2a2 2 0 0 0-2 2v18l4-4h14a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2H4z',
    send:'M2.01 21 23 12 2.01 3 2 10l15 2-15 2z',
    close:'M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z',
    user:'M12 12a4 4 0 1 0-4-4 4 4 0 0 0 4 4m0 2c-4.42 0-8 2-8 4.5V21h16v-2.5c0-2.5-3.58-4.5-8-4.5z',
    wa:'M20.52 3.48A11.86 11.86 0 0 0 12.07 0C5.5 0 .16 5.34.16 11.9c0 2.1.55 4.15 1.6 5.96L0 24l6.3-1.65a11.9 11.9 0 0 0 5.76 1.47h.01c6.56 0 11.9-5.34 11.9-11.9 0-3.18-1.24-6.17-3.45-8.44zM12.07 21.8h-.01a9.9 9.9 0 0 1-5.04-1.38l-.36-.21-3.74.98 1-3.64-.24-.38a9.86 9.86 0 0 1-1.51-5.27c0-5.45 4.44-9.89 9.9-9.89 2.64 0 5.12 1.03 6.99 2.9a9.82 9.82 0 0 1 2.9 6.99c0 5.45-4.44 9.9-9.89 9.9zm5.43-7.41c-.3-.15-1.77-.87-2.04-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.5h-.57c-.2 0-.52.07-.79.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.22 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.27.49 1.7.63.71.23 1.36.2 1.87.12.57-.09 1.77-.72 2.02-1.42.25-.7.25-1.3.17-1.42-.07-.12-.27-.2-.57-.35z',
    form:'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6m4 18H6V4h7v5h5v11M8 12h8v2H8v-2m0 4h8v2H8v-2z',
    tick:'M1 5l3 3 6-6M6 8l3 3 6-6',
    minimize:'M16 3H1v18h16V3zm-2 16H4V5h10v14zm-2-6v-2H6v2zm2 4H4v-2h10v2z',
  };
  function nowTime(){try{return new Date().toLocaleTimeString([], {hour:'numeric',minute:'2-digit'});}catch(e){return '';}}
  function renderBody(target, text){
    const src=String(text||''); const lines=src.split(/\r?\n/);
    let ul=null; function flush(){ul=null;}
    function inline(str){
      const re=/\*\*(.+?)\*\*/g; let i=0,m,frag=document.createDocumentFragment();
      while((m=re.exec(str))){
        if(m.index>i) frag.appendChild(document.createTextNode(str.slice(i,m.index)));
        const b=document.createElement('strong'); b.textContent=m[1]; frag.appendChild(b); i=m.index+m[0].length;
      }
      if(i<str.length) frag.appendChild(document.createTextNode(str.slice(i)));
      return frag;
    }
    for(let idx=0; idx<lines.length; idx++){
      const line=lines[idx]; const bm=line.match(/^\s*[*\-]\s+(.*)$/);
      if(bm){ if(!ul){ ul=document.createElement('ul'); ul.className='bmtg-ul'; target.appendChild(ul); } const li=document.createElement('li'); li.appendChild(inline(bm[1])); ul.appendChild(li); continue; }
      flush();
      if(line.trim()===''){ if(target.lastChild) target.appendChild(document.createElement('br')); continue; }
      const p=document.createElement('p'); p.className='bmtg-p'; p.appendChild(inline(line)); target.appendChild(p);
    }
  }
  function unclearInput(text){
    const t=String(text||'').trim().toLowerCase();
    if(t.length < 2) return true;
    if(/^[?.!,\s]+$/.test(t)) return true;
    const words=t.replace(/[^a-z0-9\s]/g,'').trim();
    if(words.length > 0 && words.length <= 2) return true;
    if(/^(ok|okay|k|hmm|hm|idk|dunno|na|nope|yep|ya|hi|hello|hey|test|asd+|qwerty)$/i.test(words)) return true;
    return false;
  }
  function applyUiVars(node){
    if(!node || !node.style) return;
    const map = {
      '--bmtg-header':UI.headerBg,'--bmtg-header-accent':UI.headerAccent,'--bmtg-chat-bg':UI.chatBg,
      '--bmtg-in':UI.incomingBg,'--bmtg-out':UI.outgoingBg,'--bmtg-accent':UI.accent,
      '--bmtg-text':UI.textColor,'--bmtg-muted':UI.mutedColor,'--bmtg-tick':UI.tickColor,'--bmtg-surface':UI.surfaceBg,
      '--bmtg-font-family':UI.fontFamily||'inherit','--bmtg-font-size':UI.fontSize+'px','--bmtg-headline-size':UI.headlineSize+'px',
      '--bmtg-tagline-size':UI.taglineSize+'px','--bmtg-timestamp-size':UI.timestampSize+'px',
      '--bmtg-button-bg':UI.buttonBg,'--bmtg-button-text':UI.buttonText,'--bmtg-button-font-size':UI.buttonFontSize+'px','--bmtg-button-radius':UI.buttonRadius+'px'
    };
    for(const k in map) node.style.setProperty(k, map[k]);
  }
  function storageKey(sessionId){ return 'bmtg_chat_msgs_' + String(sessionId); }
  function saveMessages(sessionId, messages){
    try{ if(sessionId && Array.isArray(messages)) localStorage.setItem(storageKey(sessionId), JSON.stringify(messages)); }catch(e){}
  }
  function loadMessages(sessionId){
    try{ if(!sessionId) return null; const raw=localStorage.getItem(storageKey(sessionId)); if(raw){ const d=JSON.parse(raw); return Array.isArray(d)?d:null; } }catch(e){}
    return null;
  }
  function clearMessages(sessionId){
    try{ if(sessionId) localStorage.removeItem(storageKey(sessionId)); }catch(e){}
  }
  function init(mount){
    if(!mount || mount.__bmtgInit) return; mount.__bmtgInit=true;
    const launcher=el('button','bmtg-chat-launcher'); launcher.type='button'; launcher.setAttribute('aria-label','Open chat');
    if(UI.iconUrl){ const li=document.createElement('img'); li.src=UI.iconUrl; li.alt=''; li.style.width='30px'; li.style.height='30px'; li.style.borderRadius='50%'; li.style.objectFit='cover'; launcher.appendChild(li); }
    else { launcher.appendChild(svg(ICONS.chat)); }

    const panel=el('div','bmtg-chat-panel'); panel.setAttribute('role','dialog'); panel.setAttribute('aria-label', UI.headerTitle || 'BM Travel Group Chat');
    const header=el('div','bmtg-chat-header bmtg-chat-header-compact');
    const avatar=el('div','bmtg-avatar bmtg-avatar-lg');
    if(UI.iconUrl){ const im=document.createElement('img'); im.src=UI.iconUrl; im.alt='BM Travel Group'; im.style.width='100%'; im.style.height='100%'; im.style.borderRadius='50%'; im.style.objectFit='cover'; avatar.appendChild(im); }
    else { avatar.appendChild(svg(ICONS.user)); }
    const htext=el('div','bmtg-htext'); htext.innerHTML='<div class="bmtg-title"></div>' + (UI.headerTagline ? '<div class="bmtg-sub"></div>' : '');
    htext.querySelector('.bmtg-title').textContent = UI.headerTitle || 'BM Travel Group Chat';
    if(UI.headerTagline){ htext.querySelector('.bmtg-sub').textContent = UI.headerTagline; }

    // Minimize / Cancel button: hides panel but keeps the session and messages alive.
    const cancelBtn=el('button','bmtg-cancel'); cancelBtn.type='button'; cancelBtn.setAttribute('aria-label','Minimize chat'); cancelBtn.appendChild(svg(ICONS.minimize));
    const closeBtn=el('button','bmtg-close'); closeBtn.type='button'; closeBtn.setAttribute('aria-label','Close chat'); closeBtn.appendChild(svg(ICONS.close));
    header.appendChild(avatar); header.appendChild(htext); header.appendChild(cancelBtn); header.appendChild(closeBtn);

    const msgs=el('div','bmtg-chat-messages'); msgs.setAttribute('aria-live','polite');
    if(UI.iconUrl){ const wm=el('div','bmtg-watermark'); wm.style.backgroundImage='url("'+String(UI.iconUrl).replace(/"/g,'\\"')+'")'; msgs.appendChild(wm); }
    const typing=el('div','bmtg-typing'); typing.style.display='none';
    const tb=el('div','bmtg-typing-bubble'); tb.appendChild(el('span','bmtg-dot')); tb.appendChild(el('span','bmtg-dot')); tb.appendChild(el('span','bmtg-dot')); typing.appendChild(tb);

    const quickWrap=el('div','bmtg-quick-wrap'); quickWrap.style.display='none';

    const leadForm=el('div','bmtg-lead-form');
    leadForm.innerHTML='<p class="bmtg-form-title">Share your details</p>'+
      '<label for="bmtg-lead-name">Name</label><input type="text" id="bmtg-lead-name" placeholder="Your name">'+
      '<label for="bmtg-lead-email">Email</label><input type="email" id="bmtg-lead-email" placeholder="Email address">'+
      '<label for="bmtg-lead-phone">Phone</label><input type="text" id="bmtg-lead-phone" placeholder="Phone number">'+
      '<label for="bmtg-lead-req">Travel requirements</label><textarea id="bmtg-lead-req" placeholder="Destinations, dates, interests"></textarea>'+
      '<label class="bmtg-consent-row"><input type="checkbox" id="bmtg-consent-cb"> <span>I consent to share my details with BM Travel Group so the team can assist me.</span></label>'+
      '<button type="button" class="bmtg-submit" id="bmtg-lead-submit">Submit</button>';

    const inputWrap=el('div','bmtg-chat-input');
    const ta=document.createElement('textarea'); ta.rows=1; ta.placeholder='Type a message'; ta.setAttribute('aria-label','Message');
    const send=el('button','bmtg-icon-btn bmtg-send-btn'); send.type='button'; send.setAttribute('aria-label','Send');
    if(UI.iconUrl){ const sim=document.createElement('img'); sim.src=UI.iconUrl; sim.alt='Send'; sim.className='bmtg-send-logo'; send.appendChild(sim); }
    else { send.appendChild(svg(ICONS.send)); }
    inputWrap.appendChild(ta); inputWrap.appendChild(send);

    panel.appendChild(header); panel.appendChild(msgs); panel.appendChild(typing); panel.appendChild(quickWrap); panel.appendChild(leadForm); panel.appendChild(inputWrap);
    document.body.appendChild(launcher); document.body.appendChild(panel);
    applyUiVars(launcher); applyUiVars(panel);

    let session=null, busy=false, started=false;

    function restoreSession(){
      try{
        const raw=localStorage.getItem('bmtg_chat_session');
        if(raw){
          const d=JSON.parse(raw);
          if(d.session_id && d.session_token){
            session={session_id:d.session_id,session_token:d.session_token};
            return true;
          }
        }
      }catch(e){}
      return false;
    }
    function saveSession(){
      try{
        if(session){
          localStorage.setItem('bmtg_chat_session', JSON.stringify({session_id:session.session_id,session_token:session.session_token}));
        }
      }catch(e){}
    }
    async function fetchHistory(){
      try{
        const d=await api('/message',{message:'__history__'});
      }catch(e){}
    }

    function wantsLeadForm(text){
      const t=String(text||'').toLowerCase();
      return /(\bshare\b.*\b(detail|info|contact|number|email|phone)\b|\bcontact\s*(me|you|team|form|details?)\b|\bmy\s*(details?|number|email|phone|contact)\b|\blead\s*form\b|\bcallback\b|\bcall\s*me\b|\breach\s*me\b|\bsend\s*(my\s*)?details\b|\bget\s*in\s*touch\b)/i.test(t);
    }
    function wantsWhatsapp(text){
      const t=String(text||'').toLowerCase();
      return /(\bwhatsapp\b|\bwa\b\b|\bchat\s*on\s*whatsapp\b|\bwhats\s*app\b|\blink\s*to\s*connect\b|\bconnect\s*on\s*whatsapp\b)/i.test(t);
    }
    function toggleLead(show){ leadForm.classList.toggle('open', !!show); if(show){ setTimeout(()=>leadForm.scrollIntoView({block:'nearest'}), 50); } }
    function renderQuick(){
      const qs = Array.isArray(BMTGChatbot.quickQuestions) ? BMTGChatbot.quickQuestions.filter(Boolean) : [];
      if(!qs.length) return;
      quickWrap.innerHTML=''; quickWrap.style.display='flex';
      qs.slice(0,8).forEach(function(q){
        const b=el('button','bmtg-quick', String(q)); b.type='button';
        b.addEventListener('click', function(){ quickWrap.style.display='none'; ta.value=String(q); doSend(); });
        quickWrap.appendChild(b);
      });
    }

    function addMsg(role,text,image,status){
      const m=el('div','bmtg-msg '+(role==='user'?'user':'assistant'));
      if(text){
        const t=el('div','bmtg-body'); renderBody(t, text); m.appendChild(t);
        try{
          const re=/https?:\/\/[^\s<>"')]+/g; const walker=document.createTreeWalker(t, NodeFilter.SHOW_TEXT, null);
          const nodes=[]; while(walker.nextNode()) nodes.push(walker.currentNode);
          nodes.forEach(function(n){
            const val=n.nodeValue||''; if(!re.test(val)) return; re.lastIndex=0; let i=0, m2, frag=document.createDocumentFragment();
            while((m2=re.exec(val))){
              if(m2.index>i) frag.appendChild(document.createTextNode(val.slice(i,m2.index)));
              const a=document.createElement('a'); a.href=m2[0]; a.textContent=m2[0]; a.target='_blank'; a.rel='noopener noreferrer'; a.className='bmtg-link';
              if(/bmtg_itinerary_pdf|\.pdf(\?|$)/i.test(m2[0])) a.textContent='Download itinerary (PDF)';
              frag.appendChild(a); i=m2.index+m2[0].length;
            }
            if(i<val.length) frag.appendChild(document.createTextNode(val.slice(i)));
            if(n.parentNode) n.parentNode.replaceChild(frag,n);
          });
        }catch(e){}
      }
      if(image && image.url){ const im=document.createElement('img'); im.src=image.url; im.alt=image.alt||'Travel inspiration'; im.loading='lazy'; m.appendChild(im);
        if(image.credit){ const c=el('div','bmtg-caption', image.credit); m.appendChild(c); } }
      const meta=el('span','bmtg-meta'); meta.appendChild(document.createTextNode(nowTime()));
      if(role==='user'){ const ticks=el('span','bmtg-ticks'+(status==='pending'?' pending':'')); ticks.innerHTML='<svg viewBox="0 0 16 11" aria-hidden="true"><path d="M11.07.5L4.5 7.07 1.43 4 .5 4.93l4 4 7.5-7.5L11.07.5zm3.5 0L7.99 7.07 6.93 6l-.93.93 2 2 7.5-7.5L14.57.5z"/></svg>'; ticks.title=status==='pending'?'Sent':'Delivered'; meta.appendChild(ticks); }
      m.appendChild(meta);
      msgs.appendChild(m); msgs.scrollTop=msgs.scrollHeight; return m;
    }
    function markDelivered(m){ if(!m) return; const t=m.querySelector('.bmtg-ticks'); if(t){ t.classList.remove('pending'); t.title='Delivered'; } }
    async function api(path, body){
      const r=await fetch(BMTGChatbot.restUrl+path,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':BMTGChatbot.nonce},body:JSON.stringify(Object.assign({},session||{},body||{}))});
      const d=await r.json().catch(()=>({})); if(!r.ok) throw new Error(d.error||'Request failed'); return d;
    }
    async function ensureSession(){
      if(session) return session;
      if(restoreSession()) return session;
      const d=await api('/session',{});
      session={session_id:d.session_id,session_token:d.session_token};
      saveSession();
      addMsg('assistant', BMTGChatbot.greeting || 'Welcome to **BM Travel Group**.\n\nHow can I help you plan your journey?');
      if(!started){ started=true; renderQuick(); }
      return session;
    }
    function openPanel(){
      panel.classList.add('open');
      launcher.style.display='none';
      ensureSession().then(()=>{
        ta.focus();
        // Restore persisted messages for this session, if any.
        if(session){
          const persisted = loadMessages(session.session_id);
          if(persisted && persisted.length){
            // Skip the first assistant greeting if already present.
            const startIdx = msgs.querySelectorAll('.bmtg-msg').length > 0 ? 0 : 0;
            persisted.forEach(function(m){
              if(m.role === 'user') addMsg('user', m.content, null);
              else if(m.role === 'assistant') addMsg('assistant', m.content, null);
            });
          }
        }
      }).catch(()=>addMsg('assistant','Unable to start chat right now. Please try again.'));
    }
    function closePanel(){ panel.classList.remove('open'); launcher.style.display='flex'; }
    launcher.addEventListener('click', openPanel); closeBtn.addEventListener('click', closePanel);
    // Minimize / Cancel: hides the panel but keeps the session + messages alive. Launcher stays hidden until user reopens via panel toggle.
    cancelBtn.addEventListener('click', function(){ closePanel(); });

    async function doSend(){
      const text=ta.value.trim(); if(!text || busy) return; ta.value=''; ta.style.height='auto';
      if(quickWrap) quickWrap.style.display='none';
      const askLead = wantsLeadForm(text);
      const askWa = wantsWhatsapp(text);
      const userMsg=addMsg('user',text,null,'pending'); busy=true; typing.style.display='block'; msgs.scrollTop=msgs.scrollHeight;
      if(askLead){ toggleLead(true); }
      try{
        await ensureSession();
        const d=await api('/message',{message:text});
        markDelivered(userMsg); typing.style.display='none';
        const replyText = d.reply || '';
        if(replyText || d.image) addMsg('assistant', replyText, d.image||null);
        if(d.notice) addMsg('assistant', d.notice);
        if(d.pdf_url){ addMsg('assistant', 'Your itinerary is ready: ' + d.pdf_url); }
        if(d.canva && d.canva.url && !/canva/i.test(replyText)){ addMsg('assistant', '**Canva itinerary design:** '+d.canva.url); }
        if(askWa && BMTGChatbot.whatsappUrl && !/https?:\/\/wa\.me/i.test(replyText)){
          addMsg('assistant', 'WhatsApp link ready to connect: ' + BMTGChatbot.whatsappUrl);
        }
        // Persist messages after each exchange.
        try{
          const all = Array.from(msgs.querySelectorAll('.bmtg-msg')).map(function(el){
            const role = el.classList.contains('user') ? 'user' : 'assistant';
            const body = el.querySelector('.bmtg-body');
            return { role: role, content: body ? body.textContent : '', at: nowTime() };
          });
          if(session) saveMessages(session.session_id, all);
        }catch(e){}
      } catch(e){
        markDelivered(userMsg); typing.style.display='none';
        addMsg('assistant', e.message || 'Sorry, something went wrong. Please try again.');
        if(askWa && BMTGChatbot.whatsappUrl){ addMsg('assistant', 'WhatsApp link ready to connect: ' + BMTGChatbot.whatsappUrl); }
      } finally { busy=false; msgs.scrollTop=msgs.scrollHeight; }
    }
    send.addEventListener('click', doSend);
    ta.addEventListener('input', ()=>{ ta.style.height='auto'; ta.style.height=Math.min(ta.scrollHeight,100)+'px'; });
    ta.addEventListener('keydown',(e)=>{ if(e.key==='Enter' && !e.shiftKey){ e.preventDefault(); doSend(); }});

    leadForm.querySelector('#bmtg-lead-submit').addEventListener('click', async ()=>{
      try {
        await ensureSession();
        const consent = !!leadForm.querySelector('#bmtg-consent-cb').checked;
        const payload = { consent: consent, name: leadForm.querySelector('#bmtg-lead-name').value || '', email: leadForm.querySelector('#bmtg-lead-email').value || '', phone: leadForm.querySelector('#bmtg-lead-phone').value || '', requirements: leadForm.querySelector('#bmtg-lead-req').value || '' };
        await api('/lead', payload);
        addMsg('assistant','Thank you. Your details have been shared with **BM Travel Group** and our team will be in touch shortly.\n\nIs there anything else I can help you with?');
        toggleLead(false);
        try{ if(session) saveMessages(session.session_id, Array.from(msgs.querySelectorAll('.bmtg-msg')).map(function(el){ const role = el.classList.contains('user') ? 'user' : 'assistant'; const body = el.querySelector('.bmtg-body'); return { role: role, content: body ? body.textContent : '', at: nowTime() }; })); }catch(e){}
      } catch(e){ addMsg('assistant', e.message || 'Unable to submit details. Please try again.'); }
    });
  }
  document.addEventListener('DOMContentLoaded', function(){ document.querySelectorAll('[data-bmtg-chatbot]').forEach(init); });
})();