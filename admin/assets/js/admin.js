function toggleSidebar() {
  const el = document.getElementById("sidebar");
  if (el) el.classList.toggle("open");
}

function confirmAction(message) {
  return window.confirm(message || "Are you sure you want to continue?");
}
