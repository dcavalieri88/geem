(function(){
'use strict';
function norm(v){return String(v||'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim();}
function matches(name,q){var n=norm(name);if(!q)return true;return q.split(' ').every(function(t){return n.includes(t);});}
function rank(name,q){var n=norm(name);if(!q)return 3;if(n===q)return 0;if(n.startsWith(q))return 1;if(n.split(' ').some(function(w){return w.startsWith(q);}))return 2;return 3;}
function init(input){
 var select=document.getElementById(input.dataset.comitatoTarget||'');if(!select||input.dataset.comitatoReady)return;input.dataset.comitatoReady='1';
 var wrap=document.createElement('span');wrap.className='comitato-autocomplete';input.parentNode.insertBefore(wrap,input);wrap.appendChild(input);
 var panel=document.createElement('div');panel.className='comitato-suggestions';panel.hidden=true;panel.setAttribute('role','listbox');panel.id=(input.id||select.id)+'_suggestions';wrap.appendChild(panel);
 input.setAttribute('role','combobox');input.setAttribute('aria-autocomplete','list');input.setAttribute('aria-expanded','false');input.setAttribute('aria-controls',panel.id);input.autocomplete='off';
 select.classList.add('comitato-select-enhanced');select.setAttribute('aria-hidden','true');select.tabIndex=-1;
 function readOptions(){return [...select.options].filter(function(o){return o.value!==''&&!o.disabled&&!o.hidden;}).map(function(o){return{value:o.value,label:o.text.trim(),type:o.dataset.type||''};});} var options=readOptions(); select.addEventListener('geem:options-changed',function(){options=readOptions();input.value='';close();});
 var active=-1,current=[];
 function selected(){return options.find(function(o){return o.value===select.value;});}
 function syncInput(){var s=selected();if(s&&document.activeElement!==input)input.value=s.label;}
 function close(){panel.hidden=true;active=-1;input.setAttribute('aria-expanded','false');input.removeAttribute('aria-activedescendant');}
 function choose(item){if(!item)return;select.value=item.value;input.value=item.label;close();select.dispatchEvent(new Event('change',{bubbles:true}));}
 function render(){
  var q=norm(input.value);var sel=selected();
  if(sel&&q===norm(sel.label))q='';
  current=options.filter(function(o){return matches(o.label,q);}).sort(function(a,b){return rank(a.label,q)-rank(b.label,q)||a.label.localeCompare(b.label,'it');});
  panel.innerHTML='';active=-1;
  if(!current.length){var empty=document.createElement('div');empty.className='comitato-no-results';empty.textContent='Nessuna organizzazione trovata per “'+input.value.trim()+'”.';panel.appendChild(empty);}
  else{
   var count=document.createElement('div');count.className='comitato-suggestion-count';count.textContent=current.length===1?'1 organizzazione trovata':current.length+' organizzazioni trovate';panel.appendChild(count);
   current.slice(0,60).forEach(function(item,i){var b=document.createElement('button');b.type='button';b.className='comitato-suggestion';b.id=panel.id+'_'+i;b.setAttribute('role','option');b.textContent=item.label;b.addEventListener('mousedown',function(e){e.preventDefault();choose(item);});b.addEventListener('click',function(){choose(item);});panel.appendChild(b);});
   if(current.length>60){var more=document.createElement('div');more.className='comitato-suggestion-count';more.textContent='Mostrati i primi 60: aggiungi lettere per restringere.';panel.appendChild(more);}
  }
  panel.hidden=false;input.setAttribute('aria-expanded','true');
 }
 function setActive(i){var items=[...panel.querySelectorAll('.comitato-suggestion')];if(!items.length)return;active=(i+items.length)%items.length;items.forEach(function(el,j){el.classList.toggle('active',j===active);el.setAttribute('aria-selected',j===active?'true':'false');});input.setAttribute('aria-activedescendant',items[active].id);items[active].scrollIntoView({block:'nearest'});}
 input.addEventListener('input',render);
 input.addEventListener('focus',function(){input.select();render();});
 input.addEventListener('keydown',function(e){
  if(e.key==='ArrowDown'){e.preventDefault();if(panel.hidden)render();setActive(active+1);}
  else if(e.key==='ArrowUp'){e.preventDefault();if(panel.hidden)render();setActive(active-1);}
  else if(e.key==='Enter'&&!panel.hidden){var item=current[active>=0?active:(current.length===1?0:-1)];if(item){e.preventDefault();choose(item);}}
  else if(e.key==='Escape'){close();}
 });
 input.addEventListener('blur',function(){setTimeout(function(){var q=norm(input.value);var exact=options.find(function(o){return norm(o.label)===q;});if(exact&&select.value!==exact.value)choose(exact);else{close();syncInput();}},120);});
 select.addEventListener('change',syncInput);
 if(input.form)input.form.addEventListener('submit',function(e){var q=norm(input.value);var sel=selected();if(q&&(!sel||norm(sel.label)!==q)){var found=options.filter(function(o){return matches(o.label,q);});if(found.length===1){select.value=found[0].value;input.value=found[0].label;}else{e.preventDefault();render();input.focus();}}});
 syncInput();
}
function boot(){document.querySelectorAll('[data-comitato-target]').forEach(init);}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
window.GeemtComitatoAutocomplete={normalize:norm,matches:function(name,q){return matches(name,norm(q));}};
})();
