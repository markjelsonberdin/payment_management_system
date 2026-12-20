document.addEventListener('DOMContentLoaded', () => {
  const select = document.getElementById('adminReadinessTermSelect');
  const form = document.getElementById('adminReadinessTermForm');
  if (select && form) {
    select.addEventListener('change', () => {
      form.submit();
    });
  }
});
