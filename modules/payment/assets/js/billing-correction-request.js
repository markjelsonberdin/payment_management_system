(() => {
  const app=document.getElementById('billingCorrectionRequestApp');
  const form=document.getElementById('billingCorrectionRequestForm');
  const notice=document.getElementById('billingCorrectionRequestNotice');
  if(!app||!form||!notice)return;
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    const data=new FormData(form);
    const payload={
      action:'request_amount_change',
      billing_item_id:Number(data.get('billing_item_id')),
      requested_amount:String(data.get('requested_amount')||''),
      reason:String(data.get('reason')||'')
    };
    const button=form.querySelector('button[type="submit"]');
    button.disabled=true;
    notice.textContent='Submitting correction request…';
    try{
      const response=await fetch(app.dataset.api,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':app.dataset.csrf},body:JSON.stringify(payload)});
      const body=await response.json();
      if(!response.ok||!body.ok)throw new Error(body.message||body.error||'Correction request could not be submitted.');
      if(body.csrf_token)app.dataset.csrf=body.csrf_token;
      notice.textContent='Request #'+body.data.correction_request_id+' submitted for Accounting Manager review. No financial record or balance was changed.';
      form.reset();
    }catch(error){notice.textContent=error.message;}
    finally{button.disabled=false;}
  });
})();
