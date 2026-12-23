{{-- Sevof page inside Shopify admin. Holds no store data: everything comes from /api/v1/shopify/app/*. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="shopify-api-key" content="{{ $clientId }}">
    <title>Sevof</title>
    {{-- App Bridge must be the first script. It adds the session token to our same-origin fetch calls. --}}
    <script src="https://cdn.shopify.com/shopifycloud/app-bridge.js"></script>
    <script src="https://cdn.shopify.com/shopifycloud/polaris-2.js"></script>
</head>
<body>
<s-page heading="Sevof">
    <div id="app">
        <s-section><s-spinner accessibilityLabel="Loading your articles" size="large"></s-spinner></s-section>
    </div>
</s-page>

@verbatim
<script>
(() => {
    const API = '/api/v1/shopify/app';
    const POLL_MS = 10000;
    const root = document.getElementById('app');
    let timer = null;
    let requestNo = 0; // only the newest answer may draw the page

    const STATES = {
        queued: ['Waiting to be written', 'neutral'],
        writing: ['Being written', 'info'],
        paused_credit: ['Paused: out of credit', 'warning'],
        failed: ['Writing failed', 'critical'],
        ready: ['Ready to publish', 'neutral'],
        publishing: ['Publishing', 'info'],
        publish_failed: ['Publishing failed', 'critical'],
        draft: ['Draft in Shopify', 'caution'],
        published: ['Published', 'success'],
    };
    const CHANGING = ['queued', 'writing', 'publishing'];

    /** Builds an element; text is always set as text, never as HTML. */
    function el(tag, props = {}, ...children) {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(props)) {
            if (name.startsWith('on')) node.addEventListener(name.slice(2), value);
            else if (value === true) node.setAttribute(name, '');
            else if (value !== false && value != null) node.setAttribute(name, value);
        }
        node.append(...children.filter((child) => child != null));
        return node;
    }

    async function api(method, path, body) {
        const response = await fetch(API + path, {
            method,
            headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
            body: body ? JSON.stringify(body) : undefined,
        });
        const json = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(response.status < 500 && json.message ? json.message : 'Something went wrong. Please try again.');
        }
        return json;
    }

    const toast = (message, isError = false) => window.shopify?.toast?.show(message, { isError });
    const number = (value) => Number(value).toLocaleString(undefined, { maximumFractionDigits: 1 });
    const date = (iso) => new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });

    function creditSection(credit) {
        if (!credit.active) {
            return el('s-section', { heading: 'Remaining credit' },
                el('s-banner', { tone: 'warning', heading: 'No active plan' },
                    el('s-paragraph', {}, 'Your plan has ended or its credit is used up, so new articles can’t be written.')));
        }

        return el('s-section', { heading: 'Remaining credit' },
            el('s-stack', { gap: 'small' },
                el('s-heading', { fontSize: 'large-300' },
                    credit.limit > 0 ? `${number(credit.remaining)} of ${number(credit.limit)}` : number(credit.remaining)),
                el('s-paragraph', { color: 'subdued' },
                    `${credit.plan} plan` + (credit.ends_at ? `, ends ${date(credit.ends_at)}` : ''))));
    }

    function autoPublishSection(data) {
        const toggle = el('s-switch', { label: 'Publish finished articles automatically', checked: data.auto_publish });
        toggle.addEventListener('change', async () => {
            const enabled = toggle.checked;
            toggle.disabled = true;
            try {
                draw((await api('PUT', '/auto-publish', { enabled })).data);
                toast(enabled ? 'Auto-publish is on' : 'Auto-publish is off');
            } catch (error) {
                toggle.checked = !enabled;
                toggle.disabled = false;
                toast(error.message, true);
            }
        });

        let help = 'New articles wait here until you publish them.';
        if (data.auto_publish) help = 'Each new article goes live on your blog as soon as it’s finished.';
        else if (data.autopilot.enabled && data.autopilot.publishes_live) {
            help = 'Autopilot articles still go live because of your Sevof automation settings. Turn this on and off again to stop that.';
        } else if (data.autopilot.enabled) help = 'Autopilot articles arrive in Shopify as drafts. Other articles wait here until you publish them.';

        if (data.auto_publish && data.autopilot.updates_articles) {
            help += ' Automatic updates to your older articles also go live without approval.';
        }

        return el('s-section', { heading: 'Auto-publish' },
            el('s-stack', { gap: 'small' }, toggle, el('s-paragraph', { color: 'subdued' }, help)));
    }

    function articleRow(article) {
        const [label, tone] = STATES[article.state] ?? [article.state, 'neutral'];
        let action = null;

        if (article.url) {
            action = el('s-link', { href: article.url, target: '_blank', accessibilityLabel: `View ${article.title}` }, 'View');
        } else if (article.can_publish) {
            const button = el('s-button', { accessibilityLabel: `Publish ${article.title}` },
                article.state === 'publish_failed' ? 'Try again' : 'Publish');
            button.addEventListener('click', async () => {
                button.loading = true;
                try {
                    await api('POST', `/articles/${article.type}/${encodeURIComponent(article.id)}/publish`);
                    toast('Publishing started');
                } catch (error) {
                    toast(error.message, true);
                }
                button.loading = false;
                load();
            });
            action = button;
        }

        return el('s-table-row', {},
            el('s-table-cell', {}, el('s-stack', { gap: 'small-300' },
                el('s-text', { type: 'strong' }, article.title),
                article.type === 'product' ? el('s-text', { color: 'subdued' }, 'Product article') : null,
                // Table cells don't wrap by themselves; a long error would push the buttons out of view.
                article.error ? el('s-box', { maxInlineSize: '360px' }, el('s-paragraph', { tone: 'critical' }, article.error)) : null)),
            el('s-table-cell', {}, el('s-badge', { tone }, label)),
            el('s-table-cell', {}, date(article.published_at ?? article.created_at)),
            el('s-table-cell', {}, action ?? ''));
    }

    function articlesSection(data) {
        if (!data.articles.length) {
            return el('s-section', { heading: 'Recent articles' },
                el('s-paragraph', {}, 'No articles yet. Create one in Sevof and it will show up here.'));
        }

        return el('s-section', { heading: 'Recent articles', padding: 'none' },
            el('s-table', {},
                el('s-table-header-row', {},
                    el('s-table-header', { listSlot: 'primary' }, 'Article'),
                    el('s-table-header', { listSlot: 'inline' }, 'Status'),
                    el('s-table-header', { listSlot: 'labeled' }, 'Date'),
                    el('s-table-header', { listSlot: 'secondary' }, 'Action')),
                el('s-table-body', {}, ...data.articles.map(articleRow))));
    }

    function draw(data) {
        requestNo++; // drop answers that were requested before this one
        clearTimeout(timer);

        if (!data.connected) {
            root.replaceChildren(el('s-section', { heading: 'Connect your store' },
                el('s-stack', { gap: 'base' },
                    el('s-paragraph', {}, 'Sign in to Sevof and choose the website this store belongs to. Then come back to this page.'),
                    el('s-button', { variant: 'primary', href: data.connect_url, target: '_blank' }, 'Connect to Sevof'))));
            return;
        }

        root.replaceChildren(el('s-stack', { gap: 'base' },
            data.connection_error
                ? el('s-banner', { tone: 'critical', heading: 'Reconnect your store' }, el('s-paragraph', {}, data.connection_error))
                : null,
            creditSection(data.credit),
            autoPublishSection(data),
            articlesSection(data),
            el('s-section', {}, el('s-link', { href: data.sevof_url, target: '_blank' }, `Open ${data.site} in Sevof`))));

        if (data.articles.some((article) => CHANGING.includes(article.state))) schedule();
    }

    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(() => (document.hidden ? schedule() : load(true)), POLL_MS);
    }

    async function load(background = false) {
        const mine = ++requestNo;
        try {
            const { data } = await api('GET', '/overview');
            if (mine === requestNo) draw(data);
        } catch (error) {
            if (mine !== requestNo) return;
            if (background) return schedule();
            root.replaceChildren(el('s-banner', { tone: 'critical', heading: 'Couldn’t load your articles' },
                el('s-paragraph', {}, error.message),
                el('s-button', { slot: 'secondary-actions', onclick: () => load() }, 'Try again')));
        }
    }

    // Coming back from connecting the store or from Sevof: show the current state.
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(true); });
    load();
})();
</script>
@endverbatim
</body>
</html>
