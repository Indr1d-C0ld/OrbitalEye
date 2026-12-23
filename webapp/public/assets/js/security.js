/**
 * Ogni richiesta che modifica qualcosa porta il token della sessione (vedi
 * Security.php). Qui, una volta per tutte: chi scrive una fetch nuova non se
 * ne può dimenticare. Il token non esce mai verso altri siti.
 */
(function () {
  const meta = document.querySelector('meta[name="csrf-token"]');
  const token = meta ? meta.content : '';
  const original = window.fetch.bind(window);
  window.fetch = function (input, init) {
    const request = typeof Request !== 'undefined' && input instanceof Request ? input : null;
    const method = String((init && init.method) || (request && request.method) || 'GET').toUpperCase();
    const url = new URL(request ? request.url : input, document.baseURI);
    if (token && !['GET', 'HEAD', 'OPTIONS'].includes(method) && url.origin === window.location.origin) {
      const headers = new Headers((init && init.headers) || (request && request.headers) || {});
      headers.set('X-CSRF-Token', token);
      init = { ...init, headers };
    }
    return original(input, init);
  };
})();
