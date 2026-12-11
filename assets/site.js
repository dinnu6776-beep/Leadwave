(function () {
  document.documentElement.classList.add('js');

  var t = document.querySelector('.nav-toggle'), links = document.getElementById('nav-links');
  if (t && links) t.addEventListener('click', function () {
    var open = links.classList.toggle('open');
    t.setAttribute('aria-expanded', open ? 'true' : 'false');
  });

  // Hero chat: messages appear one by one, once.
  var steps = document.querySelectorAll('.chat-body [data-step]');
  if (!steps.length) return;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  steps.forEach(function (el, i) {
    if (reduce) { el.classList.add('show'); return; }
    setTimeout(function () { el.classList.add('show'); }, 500 + i * 900);
  });
})();
