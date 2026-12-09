(function () {
    'use strict';

    const form = document.querySelector('[data-organization-address-form]');
    if (!form) return;

    const input = form.elements.street_address;
    const token = form.elements.session_token;
    const suggestions = form.querySelector('[data-address-suggestions]');
    const options = form.querySelector('[data-address-options]');
    const status = form.querySelector('[data-address-status]');
    let timer;
    let activeRequest;
    let sequence = 0;

    function clearSuggestions() {
        clearTimeout(timer);
        activeRequest?.abort();
        sequence++;
        options.replaceChildren();
        suggestions.hidden = true;
        status.textContent = '';
    }

    input.addEventListener('input', function () {
        clearSuggestions();
        const query = input.value.trim();
        if (query.length < 4) {
            token.value = '';
            return;
        }
        if (!token.value) token.value = crypto.randomUUID();
        const current = sequence;
        timer = setTimeout(async function () {
            activeRequest = new AbortController();
            try {
                const response = await fetch(form.dataset.autocompleteUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    signal: activeRequest.signal,
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': form.elements._token.value,
                    },
                    body: JSON.stringify({ input: query, session_token: token.value }),
                });
                if (!response.ok) throw new Error('Unavailable');
                const data = await response.json();
                if (current !== sequence) return;
                options.replaceChildren();
                for (const text of data.suggestions) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn btn-outline-secondary text-start';
                    button.textContent = text;
                    button.addEventListener('click', function () {
                        input.value = text;
                        clearSuggestions();
                        input.focus();
                        status.textContent = 'Suggestion selected. Verify the address to continue.';
                    });
                    options.append(button);
                }
                suggestions.hidden = options.childElementCount === 0;
                status.textContent = suggestions.hidden
                    ? 'No suggestions. Enter the complete address and verify it.'
                    : 'Address suggestions available. Use Tab to select a suggestion.';
            } catch (error) {
                if (error.name !== 'AbortError' && current === sequence) {
                    status.textContent = 'Suggestions are unavailable. Enter the complete address and verify it.';
                }
            }
        }, 400);
    });

    form.addEventListener('submit', clearSuggestions);
    form.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            clearSuggestions();
            input.focus();
        }
    });
})();
