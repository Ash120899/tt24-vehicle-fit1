jQuery(function($){
  $('#tt24-auto').on('click', function(){
    var $btn = $(this);
    $btn.prop('disabled', true).text('Ermittle...');
    $.post(ajaxurl, {
      action: TT24TEC.action,
      nonce: TT24TEC.nonce,
      post_id: $('#post_ID').val()
    }, function(resp){
      $btn.prop('disabled', false).text('Automatisch ermitteln');
      var $box = $('#tt24-compat-result').empty();
      if(!resp || !resp.success){ 
        $box.text('Fehler: ' + (resp && resp.data && resp.data.message ? resp.data.message : 'unbekannt')); 
        return;
      }
      var d = resp.data;
      var html = '<p><strong>articleId:</strong> '+d.articleId+'</p>';
      d.manufacturers.forEach(function(m){
        html += '<div class="tt24-manu"><strong>'+m.manuName+'</strong></div>';
      });
      $box.html(html);
    });
  });
});