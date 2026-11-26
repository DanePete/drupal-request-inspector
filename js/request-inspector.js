/**
 * @file
 * The request inspector's live list, query filter and timeline bars.
 *
 * Everything received from the server is written with textContent, never as
 * markup, so captured URLs and messages cannot inject anything into the page.
 */
((Drupal, drupalSettings, once) => {
  /**
   * Builds one row of the captured requests table.
   *
   * @param {object} item
   *   A captured request, as plain text fields.
   *
   * @return {HTMLTableRowElement}
   *   The row.
   */
  function buildRow(item) {
    const row = document.createElement('tr');
    row.className = `ri-row--${item.severity}`;
    row.dataset.riToken = item.token;
    const add = (text) => {
      const cell = row.insertCell();
      cell.textContent = text;
      return cell;
    };
    add(item.time);
    const request = row.insertCell();
    const link = document.createElement('a');
    link.href = item.url;
    link.textContent = item.request;
    request.appendChild(link);
    if (item.parent) {
      const parent = document.createElement('span');
      parent.className = 'ri-parent';
      parent.textContent = item.parent;
      request.appendChild(parent);
    }
    add(item.kind);
    add(item.status);
    add(item.total);
    add(item.queries);
    add(item.dpc);
    add(item.attention);
    return row;
  }

  /**
   * Keeps the list of captured requests up to date while it is open.
   *
   * It asks for the list every few seconds, only while the tab is visible,
   * the inspector is on and the developer has not paused it, and announces
   * new requests politely rather than re-reading the table. Rows already
   * shown stay the same elements, and nothing moves while the pointer is over
   * the list or focus is in it: the change waits until they leave, so a row
   * is never swapped out from under someone about to click it.
   */
  Drupal.behaviors.requestInspectorLive = {
    attach(context) {
      once('request-inspector-live', '[data-ri-recent]', context).forEach(
        (table) => {
          const config = drupalSettings.requestInspector || {};
          const status = document.querySelector('[data-ri-status]');
          const pause = document.querySelector('[data-ri-pause]');
          if (!config.recentUrl || !status || !pause) {
            return;
          }
          let known = new Set(
            Array.from(table.querySelectorAll('[data-ri-token]')).map(
              (row) => row.dataset.riToken,
            ),
          );
          let paused = false;
          let active = Boolean(config.active);
          let timer = null;
          let polling = false;
          let pending = null;

          const announce = (text) => {
            status.textContent = text;
          };

          const schedule = () => {
            window.clearTimeout(timer);
            if (!paused && active) {
              // eslint-disable-next-line no-use-before-define
              timer = window.setTimeout(poll, config.interval);
            }
          };

          // The pointer is over the list, or focus is in it.
          const holding = () =>
            table.matches(':hover') || table.contains(document.activeElement);

          const apply = (data) => {
            const fresh = data.items.filter((item) => !known.has(item.token));
            // Update when anything changed, including captures that expired,
            // but announce only the new ones. Rows already shown are kept as
            // they are, the same elements, in their new order.
            if (fresh.length || data.items.length !== known.size) {
              const body = table.tBodies[0] || table.createTBody();
              const shown = new Map(
                Array.from(body.querySelectorAll('tr[data-ri-token]')).map(
                  (row) => [row.dataset.riToken, row],
                ),
              );
              body.replaceChildren(
                ...data.items.map(
                  (item) => shown.get(item.token) || buildRow(item),
                ),
              );
              if (!data.items.length) {
                const cell = body.insertRow().insertCell();
                cell.colSpan = table.tHead
                  ? table.tHead.rows[0].cells.length
                  : 1;
                cell.className = 'empty message';
                cell.textContent = Drupal.t(
                  'Nothing captured yet. Turn the inspector on, then use the site in another tab or window: your requests appear here as they happen.',
                );
              }
              known = new Set(data.items.map((item) => item.token));
            }
            if (fresh.length) {
              announce(
                Drupal.formatPlural(
                  fresh.length,
                  '1 new request captured.',
                  '@count new requests captured.',
                ),
              );
            }
          };

          // Apply what arrived while the pointer or focus was in the list.
          const flush = () => {
            if (pending && !paused && !holding()) {
              const data = pending;
              pending = null;
              apply(data);
            }
          };
          table.addEventListener('mouseleave', flush);
          table.addEventListener('focusout', (event) => {
            if (!table.contains(event.relatedTarget)) {
              window.setTimeout(flush, 0);
            }
          });

          const poll = () => {
            if (polling || paused) {
              return;
            }
            if (document.hidden) {
              schedule();
              return;
            }
            polling = true;
            fetch(config.recentUrl, {
              credentials: 'same-origin',
              cache: 'no-store',
              headers: { Accept: 'application/json' },
            })
              .then((response) => {
                if (!response.ok) {
                  throw new Error(response.statusText);
                }
                return response.json();
              })
              .then((data) => {
                polling = false;
                // Paused while the request was on its way: leave the list
                // exactly as the developer paused it.
                if (paused) {
                  return;
                }
                if (holding()) {
                  // Announce now; show when the pointer or focus leaves.
                  const waiting = data.items.filter(
                    (item) => !known.has(item.token),
                  ).length;
                  if (waiting && (!pending || waiting !== pending.waiting)) {
                    announce(
                      Drupal.formatPlural(
                        waiting,
                        '1 new request captured. It appears when the pointer or focus leaves the list.',
                        '@count new requests captured. They appear when the pointer or focus leaves the list.',
                      ),
                    );
                  }
                  pending = { ...data, waiting };
                } else {
                  pending = null;
                  apply(data);
                }
                if (!data.active) {
                  active = false;
                  announce(
                    Drupal.t(
                      'The inspector has turned itself off. Turn it on again to keep capturing.',
                    ),
                  );
                }
                schedule();
              })
              .catch(() => {
                polling = false;
                announce(
                  Drupal.t(
                    'Live updates stopped because the list could not be loaded. Reload the page to try again.',
                  ),
                );
              });
          };

          pause.addEventListener('click', () => {
            paused = !paused;
            pause.setAttribute('aria-pressed', paused ? 'true' : 'false');
            if (paused) {
              window.clearTimeout(timer);
              pending = null;
              announce(Drupal.t('Live updates paused.'));
            } else {
              announce(Drupal.t('Live updates resumed.'));
              poll();
            }
          });
          document.addEventListener('visibilitychange', () => {
            if (!document.hidden && !paused && active) {
              poll();
            }
          });
          if (!active) {
            pause.hidden = true;
          }
          schedule();
        },
      );
    },
  };

  /**
   * Filters the rows of a table by the text typed into a search box.
   */
  Drupal.behaviors.requestInspectorFilter = {
    attach(context) {
      once('request-inspector-filter', '[data-ri-filter]', context).forEach(
        (input) => {
          const table = document.getElementById(input.dataset.riFilter);
          if (!table || !table.tBodies[0]) {
            return;
          }
          const rows = Array.from(table.tBodies[0].rows);
          const status = document.createElement('p');
          status.className = 'ri-filter-status';
          status.setAttribute('role', 'status');
          input.closest('.ri-filter-wrapper').appendChild(status);
          const filter = () => {
            const term = input.value.trim().toLowerCase();
            let shown = 0;
            rows.forEach((row) => {
              const match =
                term === '' || row.textContent.toLowerCase().includes(term);
              row.hidden = !match;
              shown += match ? 1 : 0;
            });
            status.textContent =
              term === ''
                ? ''
                : Drupal.t('@shown of @total rows shown.', {
                    '@shown': shown,
                    '@total': rows.length,
                  });
          };
          // Typing fires "input"; a value set by a script or another tool
          // may come with only "change".
          input.addEventListener('input', filter);
          input.addEventListener('change', filter);
        },
      );
    },
  };

  /**
   * Positions the timeline bars from their data attributes.
   */
  Drupal.behaviors.requestInspectorBars = {
    attach(context) {
      once('request-inspector-bar', '[data-ri-bar-left]', context).forEach(
        (bar) => {
          bar.style.setProperty('--ri-bar-left', `${bar.dataset.riBarLeft}%`);
          bar.style.setProperty('--ri-bar-width', `${bar.dataset.riBarWidth}%`);
        },
      );
    },
  };
})(Drupal, drupalSettings, once);
