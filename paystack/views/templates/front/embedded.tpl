{*
* Paystack
*}
{if isset($gateway_chosen) && $gateway_chosen == 'paystack'}

<form name="custompaymentmethod" id="paystack_form" method="post" action="{$form_url}">
  <input type="hidden" name="currency_payment" value="{$currencies.0.id_currency|escape:'htmlall':'UTF-8'}" />
  <input type="hidden" name="amounttotal" value="{$total_amount|escape:'htmlall':'UTF-8'}" />
  <input type="hidden" name="email" value="{$email|escape:'htmlall':'UTF-8'}" />
  <input type="hidden" name="reference" value="{$reference|escape:'htmlall':'UTF-8'}" />
</form>
<script src="https://js.paystack.co/v1/inline.js"></script>
<script type="text/javascript">
  var handler = PaystackPop.setup({
    key: '{$key|escape:'javascript':'UTF-8' nofilter}',
    email: '{$email|escape:'javascript':'UTF-8' nofilter}',
    amount: '{$total_amount|escape:'javascript':'UTF-8' nofilter}',
    ref: '{$reference|escape:'javascript':'UTF-8' nofilter}',
    currency: '{$currency|escape:'javascript':'UTF-8' nofilter}',
    metadata:{
       "custom_fields":[
    {
      "display_name":"Plugin",
      "variable_name":"plugin",
      "value":'presta-1.7'
    }
  ]
    },
    callback: function(response){
        $( "#paystack_form" ).submit();
    },
    onClose: function(){
       
    }
  });
  handler.openIframe();
</script>
{/if}
