jQuery(function($){
  function progress(text, pct){
    $('#mcleaner-progress .text').text(text||'');
    if (typeof pct === 'number') {
      $('#mcleaner-progress .bar').css('width', Math.max(0, Math.min(100, pct)) + '%');
    }
  }
  

  $('#mcleaner-scan').on('click', function(e){
    e.preventDefault();
    progress('Scanning...', 10);
    $.post(MCLEANER.ajaxurl, {
      action: 'mcleaner_scan',
      nonce: MCLEANER.nonce,
      dry: $('#mcleaner-dry-run').is(':checked') ? 1 : 0,
      low: $('#mcleaner-low-resource').is(':checked') ? 1 : 0
    }, function(res){
      if (res && res.success) {
        progress('Scan complete (' + res.data.count + ' files)', 100);
        location.reload();
      } else {
        progress('Scan failed', 0);
      }
    });
  });

  $('#mcleaner-clear').on('click', function(e){
    e.preventDefault();
    progress('Clearing cache...', 20);
    $.post(MCLEANER.ajaxurl, { action:'mcleaner_clear_cache', nonce:MCLEANER.nonce }, function(res){
      progress('Cache cleared', 100);
      location.reload();
    });
  });

  $(document).on('click', '#mcleaner-delete', function(e){
    e.preventDefault();
    var ids = [];
    $('input[name="mcleaner_ids[]"]:checked').each(function(){ ids.push($(this).val()); });
    if (!ids.length) { alert('No unused files selected'); return; }
    var dry = $('#mcleaner-dry-run').is(':checked') ? 1 : 0;
    if (!dry && !confirm('Delete selected attachments permanently? This cannot be undone.')) return;
    progress(dry ? 'Dry run...' : 'Deleting...', 30);
    $.post(MCLEANER.ajaxurl, { action:'mcleaner_delete', nonce:MCLEANER.nonce, ids:ids, dry:dry }, function(res){
      if (res && res.success) {
        progress((dry?'Dry run complete: ':'Deleted: ') + res.data.deleted.length + ' items', 100);
        if (!dry) location.reload();
      } else {
        progress('Delete failed', 0);
      }
    });
  });

  $(document).on('click', '.mcleaner-locations', function(){
    var txt = $(this).siblings('.mcleaner-locations-data').val() || 'No locations';
    $('#mcleaner-modal-body').text(txt);
    $('#mcleaner-modal').show();
  });
  $(document).on('click', '.mcleaner-close', function(){ $('#mcleaner-modal').hide(); });
});
