/**
 * Pila dell'annulla (analyze.js). Ogni voce sa disfarsi da sola e può passare
 * dal server: esce dalla pila solo quando ci è riuscita, e se ne annulla una
 * alla volta. Prima usciva subito, e senza rete andava persa.
 *
 * @param {Function} [changed] fn({ size, running }) a ogni cambiamento
 */
function createUndoStack(changed = () => {}) {
  const stack = [];
  let running = false;
  const tell = () => changed({ size: stack.length, running });
  return {
    push(fn) { stack.push(fn); tell(); },
    /** @return {Promise<boolean>} annullato? */
    async undo() {
      if (running || !stack.length) return false;
      const fn = stack[stack.length - 1];
      // Per posizione e non pop(): mentre si annulla può arrivarne un'altra.
      const drop = () => stack.splice(stack.indexOf(fn), 1);
      running = true;
      tell();
      try {
        await fn();
        drop();
        return true;
      } catch (err) {
        // Ciò che la voce modificherebbe non esiste più sul server: non
        // riuscirà mai, e terrebbe bloccate quelle sotto.
        if (err && err.status === 404) drop();
        return false;
      } finally {
        running = false;
        tell();
      }
    },
  };
}

if (typeof module !== 'undefined') module.exports = { createUndoStack };
