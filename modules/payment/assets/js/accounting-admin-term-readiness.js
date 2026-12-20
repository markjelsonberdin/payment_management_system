document.addEventListener('DOMContentLoaded', () => {
  const select = document.getElementById('adminReadinessTermSelect');
  const form = document.getElementById('adminReadinessTermForm');
  if (select && form) {
    select.addEventListener('change', () => {
      form.submit();
    });
  }
  const app = document.getElementById('adminTermReadinessApp');
  const loadError = app?.dataset?.loadError || '';
  if (loadError && window.smsPopup?.notify) {
    window.smsPopup.notify({
      type: 'warning',
      title: 'Term readiness notice',
      message: loadError,
    });
  }
});
