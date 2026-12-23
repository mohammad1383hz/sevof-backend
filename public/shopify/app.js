/*
 * The Sevof app inside Shopify admin (resources/views/shopify/app.blade.php).
 * Screens: overview, SEO Doctor, collections, products, past articles, automation. The current screen is in the
 * URL hash (#/doctor/title_missing). Data comes from /api/v1/shopify/app/*; text is always set as text, never as HTML.
 */
(() => {
    const API = '/api/v1/shopify/app';
    const POLL_MS = 5000;
    const root = document.getElementById('app');
    let timer = null;
    let requestNo = 0; // only the newest answer may draw the page
    let shownRoute = null;

    // ---------- Small helpers ----------

    function el(tag, props = {}, ...children) {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(props)) {
            if (name.startsWith('on')) node.addEventListener(name.slice(2), value);
            else if (value === true) node.setAttribute(name, '');
            else if (value !== false && value != null) node.setAttribute(name, value);
        }
        node.append(...children.flat().filter((child) => child != null && child !== false));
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
            const error = new Error(response.status < 500 && json.message ? json.message : 'Something went wrong. Please try again.');
            error.code = json.code;
            throw error;
        }
        return json;
    }

    const query = (params) => {
        const pairs = Object.entries(params).filter(([, value]) => value !== '' && value != null);
        return pairs.length ? '?' + new URLSearchParams(pairs) : '';
    };
    const toast = (message, isError = false) => window.shopify?.toast?.show(message, { isError });
    const number = (value) => Number(value).toLocaleString(undefined, { maximumFractionDigits: 1 });
    const plural = (count, one, many = one + 's') => `${number(count)} ${Number(count) === 1 ? one : many}`;
    const date = (iso) => new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    const credits = (value) => (value > 0 ? `about ${plural(value, 'credit')}` : 'no credits');
    const plain = (html) => new DOMParser().parseFromString(html ?? '', 'text/html').body.textContent.trim();
    const path = (url) => { try { return decodeURI(new URL(url).pathname); } catch { return url ?? ''; } };
    /** Links from store data may only open web pages. */
    const webUrl = (url) => (/^https?:\/\//i.test(url ?? '') ? url : null);

    const text = (value, props = {}) => el('s-paragraph', props, String(value));
    const muted = (value) => text(value, { color: 'subdued' });
    const strong = (value) => el('s-text', { type: 'strong' }, String(value));
    const badge = ([label, tone]) => el('s-badge', { tone }, label);
    const stack = (...children) => el('s-stack', { gap: 'base' }, ...children);
    const tight = (...children) => el('s-stack', { gap: 'small-300' }, ...children);
    const inline = (...children) => el('s-stack', { direction: 'inline', gap: 'small', alignItems: 'center' }, ...children);
    const filters = (...children) => el('s-grid', { gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 260px))', gap: 'small', alignItems: 'end' }, ...children);
    const section = (heading, ...children) => el('s-section', { heading }, stack(...children));
    const banner = (tone, heading, message, ...more) => el('s-banner', { tone, heading }, message ? text(message) : null, ...more);
    const external = (url, label) => (webUrl(url) ? el('s-link', { href: url, target: '_blank' }, label) : el('s-text', {}, label));
    const go = (route) => { location.hash = '#/' + route; };
    const goButton = (label, route, props = {}) => el('s-button', { ...props, onclick: () => go(route) }, label);

    /** A button that runs a request, shows its result and draws the screen again. */
    function action(label, run, props = {}) {
        const button = el('s-button', props, label);
        button.addEventListener('click', async () => {
            if (button.loading) return;
            button.loading = true;
            try {
                const message = await run();
                if (message) toast(message);
                shownRoute === currentRoute() && await load();
            } catch (error) {
                toast(error.message, true);
                showProblem(error.message);
            }
            button.loading = false;
        });
        return button;
    }

    /** Toasts disappear; a failed request also stays readable at the top of the screen. */
    function showProblem(message) {
        root.querySelector('[data-problem]')?.remove();
        const node = el('s-banner', { tone: 'critical', heading: 'That didn’t work', 'data-problem': true, dismissible: true }, text(message));
        root.prepend(node);
        node.scrollIntoView({ block: 'nearest' });
    }

    function select(label, value, options, onchange) {
        const node = el('s-select', { label, value }, ...options.map(([key, name]) => el('s-option', { value: key, selected: key === value }, name)));
        node.addEventListener('change', () => onchange(node.value));
        return node;
    }

    function search(label, value, onchange) {
        const node = el('s-search-field', { label, labelAccessibilityVisibility: 'exclusive', placeholder: label, value });
        node.addEventListener('change', () => onchange(node.value ?? ''));
        return node;
    }

    function table(headings, rows) {
        const slots = ['primary', 'inline', 'labeled', 'labeled', 'labeled'];
        return el('s-table', {},
            el('s-table-header-row', {}, ...headings.map((heading, i) =>
                el('s-table-header', { listSlot: i && i === headings.length - 1 ? 'secondary' : slots[i] }, heading))),
            el('s-table-body', {}, ...rows.map((cells) =>
                el('s-table-row', {}, ...cells.map((cell) => el('s-table-cell', {}, cell ?? ''))))));
    }

    /** Table cells don't wrap by themselves; long text would push the buttons out of view. */
    const wrap = (...children) => el('s-box', { maxInlineSize: '360px' }, tight(...children));

    function pager(page, pages, onpage) {
        if (pages <= 1) return null;
        return inline(
            el('s-button', { disabled: page <= 1, onclick: () => onpage(page - 1) }, 'Previous'),
            el('s-text', {}, `Page ${page} of ${pages}`),
            el('s-button', { disabled: page >= pages, onclick: () => onpage(page + 1) }, 'Next'));
    }

    /** Store or AI HTML is only shown in a frame that can't run scripts, load forms or reach this page. */
    function preview(html, title) {
        const frame = el('iframe', { sandbox: '', title, style: 'width:100%;height:200px;resize:vertical;border:1px solid #ddd;border-radius:8px;background:#fff' });
        frame.srcdoc = `<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src https:; style-src 'unsafe-inline'">`
            + `<style>body{font:14px/1.5 system-ui;margin:12px;overflow-wrap:anywhere}img{max-width:100%;height:auto}</style>${html ?? ''}`;
        return frame;
    }

    function compare(before, after) {
        return el('s-grid', { gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 'base' },
            tight(el('s-text', { color: 'subdued' }, 'Now'), before),
            tight(el('s-text', { color: 'subdued' }, 'Suggested'), after));
    }

    const valueOrEmpty = (value) => (value ? text(value) : muted('Empty'));

    // ---------- Overview ----------

    const ARTICLE_STATES = {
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

    function creditSection(credit) {
        if (!credit.active) {
            return section('Remaining credit', banner('warning', 'No active plan',
                'Your plan has ended or its credit is used up, so new articles and fixes can’t be written.'));
        }

        return section('Remaining credit',
            el('s-heading', { fontSize: 'large-300' },
                credit.limit > 0 ? `${number(credit.remaining)} of ${number(credit.limit)}` : number(credit.remaining)),
            muted(`${credit.plan} plan` + (credit.ends_at ? `, ends ${date(credit.ends_at)}` : '')));
    }

    function autoPublishSection(data) {
        const toggle = el('s-switch', { label: 'Publish finished articles automatically', checked: data.auto_publish });
        toggle.addEventListener('change', async () => {
            const enabled = toggle.checked;
            toggle.disabled = true;
            try {
                await api('PUT', '/auto-publish', { enabled });
                toast(enabled ? 'Auto-publish is on' : 'Auto-publish is off');
                await load();
            } catch (error) {
                toggle.checked = !enabled;
                toggle.disabled = false;
                toast(error.message, true);
                showProblem(error.message);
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

        return section('Auto-publish', toggle, muted(help));
    }

    function articlesSection(data) {
        if (!data.articles.length) {
            return section('Recent articles', text('No articles yet. Create one in Sevof and it will show up here.'));
        }

        return el('s-section', { heading: 'Recent articles', padding: 'none' }, table(['Article', 'Status', 'Date', 'Action'],
            data.articles.map((article) => [
                wrap(strong(article.title),
                    article.type === 'product' ? el('s-text', { color: 'subdued' }, 'Product article') : null,
                    article.error ? text(article.error, { tone: 'critical' }) : null),
                badge(ARTICLE_STATES[article.state] ?? [article.state, 'neutral']),
                date(article.published_at ?? article.created_at),
                article.url ? el('s-link', { href: article.url, target: '_blank', accessibilityLabel: `View ${article.title}` }, 'View')
                    : article.can_publish ? action(article.state === 'publish_failed' ? 'Try again' : 'Publish', async () => {
                        await api('POST', `/articles/${article.type}/${encodeURIComponent(article.id)}/publish`);
                        return 'Publishing started';
                    }, { accessibilityLabel: `Publish ${article.title}` }) : null,
            ])));
    }

    async function overview() {
        const { data } = await api('GET', '/overview');

        if (!data.connected) {
            return { bare: true, nodes: [section('Connect your store',
                text('Sign in to Sevof and choose the website this store belongs to. Then come back to this page.'),
                el('s-button', { variant: 'primary', href: data.connect_url, target: '_blank' }, 'Connect to Sevof'))] };
        }

        return {
            nodes: [
                data.connection_error ? banner('critical', 'Reconnect your store', data.connection_error) : null,
                creditSection(data.credit),
                autoPublishSection(data),
                articlesSection(data),
                el('s-section', {}, el('s-link', { href: data.sevof_url, target: '_blank' }, `Open ${data.site} in Sevof`)),
            ],
            poll: data.articles.some((article) => ['queued', 'writing', 'publishing'].includes(article.state)),
        };
    }

    // ---------- SEO Doctor ----------

    const SEVERITIES = { error: ['Error', 'critical'], warning: ['Warning', 'warning'], notice: ['Notice', 'info'] };
    const FIX_STATES = {
        generating: ['Writing a fix', 'info'], ready: ['Ready for review', 'caution'], applying: ['Updating Shopify', 'info'],
        applied: ['Fixed', 'success'], failed: ['Not fixed', 'critical'], reverted: ['Undone', 'neutral'],
    };
    const doctorState = { pages: null, category: '' };

    function scanControls(data, label) {
        const sizes = data.scan.sizes;
        const allowed = sizes.filter((size) => size.allowed);
        doctorState.pages ??= String((allowed[0] ?? sizes[0]).pages);

        return filters(
            select('Pages to check', doctorState.pages,
                allowed.map((size) => [String(size.pages), `Up to ${number(size.pages)} pages`]), (value) => { doctorState.pages = value; }),
            action(label, async () => {
                await api('POST', '/seo-audit', { pages: Number(doctorState.pages) });
                return 'The check has started';
            }, { variant: data.audit ? 'secondary' : 'primary' }));
    }

    function agentSection(data) {
        const agent = data.autofix;
        const plan = data.plan;
        const nodes = [];
        const busy = ['running', 'reverting', 'verifying'].includes(agent?.status);

        if (agent) {
            const titles = {
                running: 'Fixing your store', verifying: 'Checking the result', reverting: 'Undoing the changes', reverted: 'Changes undone',
                done: 'Fixes finished', stopped: 'Stopped', no_credit: 'Out of credit', failed: 'Stopped by a problem',
            };
            const done = `${number(agent.done ?? 0)} of ${number(agent.total ?? 0)} done`
                + (agent.skipped ? `, ${number(agent.skipped)} skipped` : '') + (agent.failed ? `, ${number(agent.failed)} failed` : '');
            nodes.push(banner(agent.status === 'failed' || agent.status === 'no_credit' ? 'warning' : busy ? 'info' : 'success', titles[agent.status] ?? 'Last run',
                [done + '.', agent.current ? `Now: ${agent.current.title} (${agent.current.where}).` : '', agent.error ?? '',
                    agent.score_after != null ? `Score: ${agent.score_before} before, ${agent.score_after} now.` : ''].filter(Boolean).join(' ')));
            const controls = [];
            if (agent.status === 'running') {
                controls.push(action('Stop', async () => { await api('POST', '/seo-audit/autofix/stop', { audit_id: agent.audit_id }); return 'Stopping after the current fix'; }));
            }
            if (agent.can_revert) {
                controls.push(action('Undo all of these changes', async () => { await api('POST', '/seo-audit/autofix/revert', { audit_id: agent.audit_id }); return 'Undoing the changes'; }, { tone: 'critical' }));
            }
            if (controls.length) nodes.push(inline(...controls));
        }

        if (plan && !busy && plan.total > 0) {
            nodes.push(
                text(`Sevof can fix ${plural(plan.total, 'problem')} for you. The changes go live in your store right away, and you can undo them.`),
                el('s-unordered-list', {}, ...plan.steps.map((step) => el('s-list-item', {}, `${step.title}: ${number(step.count)} (${credits(step.credit)})`))),
                plan.limited ? muted(`Your remaining credit covers ${number(plan.total)} of ${number(plan.total_possible)} fixes. The most important ones come first.`) : null,
                inline(action(`Fix ${plural(plan.total, 'problem')} now, ${credits(plan.credit)}`, async () => {
                    await api('POST', '/seo-audit/autofix');
                    return 'Sevof is fixing your store';
                }, { variant: 'primary', disabled: !data.can_fix })));
        } else if (plan && !busy && plan.total === 0 && plan.total_possible > 0) {
            nodes.push(banner('warning', 'Not enough credit', 'Your remaining credit doesn’t cover these fixes. Renew or upgrade your plan in Sevof.'));
        }

        return nodes.length ? section('Fix automatically', ...nodes) : null;
    }

    async function doctor() {
        const { data } = await api('GET', '/seo-audit');
        const audit = data.audit;
        const failed = audit?.status === 'failed' ? audit : data.last_failed;
        const problem = failed ? banner('warning', 'The last check didn’t finish', failed.error ?? 'Please try again.') : null;

        if (!audit || audit.status === 'failed') {
            return { nodes: [problem, section('Check your store’s SEO',
                text('Sevof opens your store’s pages like Google does and lists what holds them back. Checking is free; fixing uses credit.'),
                scanControls(data, 'Start the check'))] };
        }

        if (audit.status !== 'done') {
            return { poll: true, nodes: [section('Checking your store',
                el('s-heading', { fontSize: 'large-300' }, `${number(audit.pages_crawled)} pages checked`),
                muted(audit.status === 'analyzing' ? 'Putting the results together.' : `Up to ${number(audit.max_pages)} pages. You can leave this page; the check continues.`),
                ...(audit.recent ?? []).slice(0, 5).map((page) => muted(path(page.url))),
                inline(action('Stop and show results', async () => { await api('POST', '/seo-audit/stop'); })))] };
        }

        const groups = data.groups.filter((group) => !doctorState.category || group.category === doctorState.category);
        const fixing = ['running', 'reverting', 'verifying'].includes(data.autofix?.status)
            || data.groups.some((group) => group.fix_statuses?.generating || group.fix_statuses?.applying);

        return {
            poll: fixing,
            nodes: [
                problem,
                section('SEO score',
                    el('s-heading', { fontSize: 'large-300' }, `${audit.score} out of 100`),
                    muted(`${plural(audit.pages_crawled, 'page')} checked on ${date(audit.finished_at)}`
                        + (data.previous?.score != null ? `. The check before that scored ${data.previous.score}.` : '.')),
                    scanControls(data, 'Check again')),
                agentSection(data),
                data.groups.length === 0 ? section('Problems', text('No problems found.'))
                    : el('s-section', { heading: 'Problems', padding: 'none' },
                        el('s-box', { padding: 'base' }, filters(select('Show', doctorState.category,
                            [['', 'All problems'], ...Object.entries(data.categories)], (value) => { doctorState.category = value; load(); }))),
                        table(['Problem', 'Importance', 'Found', 'Fixable here', 'Action'], groups.map((group) => [
                            wrap(strong(group.title)),
                            badge(SEVERITIES[group.severity] ?? [group.severity, 'neutral']),
                            group.images ? plural(group.images, 'image') : number(group.count),
                            group.fixable ? number(group.fixable) : 'By hand',
                            goButton('Open', `doctor/${group.code}`, { accessibilityLabel: `Open ${group.title}` }),
                        ]))),
            ],
        };
    }

    function adviceBlock(issue, credit) {
        const advice = issue.advice;
        if (!advice || advice.status === 'failed') {
            return tight(advice?.status === 'failed' ? text(advice.error ?? 'The guide couldn’t be written.', { tone: 'critical' }) : null,
                inline(action(`Write a step-by-step guide, ${credits(credit)}`, async () => {
                    await api('POST', `/seo-audit/issues/${issue.id}/advice`);
                    return 'Writing the guide';
                }, { variant: 'tertiary' })));
        }
        if (advice.status !== 'ready') return muted('Writing the guide.');
        return stack(text(advice.summary),
            el('s-ordered-list', {}, ...advice.steps.map((step) => el('s-list-item', {}, step))),
            advice.code ? el('pre', { style: 'white-space:pre-wrap;overflow-wrap:anywhere;background:#f6f6f7;padding:12px;border-radius:8px;margin:0' }, advice.code) : null);
    }

    function fixBlock(issue, group) {
        const fix = issue.fix;
        const suggest = (label, fresh = false) => action(`${label}, ${credits(group.credit_per_fix)}`, async () => {
            await api('POST', '/seo-audit/fix', { issue_ids: [issue.id], fresh });
            return 'Writing a fix';
        });

        if (!fix) {
            if (issue.fix_via === 'product_seo') return inline(goButton('Fix it in Products', 'products'));
            return issue.fix_via ? inline(suggest('Suggest a fix')) : issue.not_fixable_reason ? muted(issue.not_fixable_reason) : null;
        }

        const discard = (label) => action(label, async () => { await api('POST', `/seo-audit/issues/${issue.id}/discard`); }, { variant: 'tertiary' });

        if (fix.status === 'ready') {
            const proposal = fix.proposal ?? {};
            let field = null;
            let content;
            if (proposal.value != null) {
                const isTitle = fix.type === 'meta_title';
                field = el(isTitle ? 's-text-field' : 's-text-area', {
                    label: isTitle ? 'New SEO title' : 'New meta description', value: proposal.value, maxLength: isTitle ? proposal.max_length ?? 60 : 170, rows: isTitle ? null : 3,
                });
                content = compare(valueOrEmpty(proposal.before), field);
            } else if (proposal.alts) {
                content = el('s-unordered-list', {}, ...proposal.alts.map((image) => el('s-list-item', {}, `${path(image.src).split('/').pop()}: “${image.alt}”`)));
            } else {
                content = text(proposal.summary ?? `${plural(proposal.count ?? proposal.dimensions?.length ?? 1, 'change')} in the page text.`);
            }
            return stack(content, inline(
                action('Apply to store', async () => {
                    await api('POST', '/seo-audit/apply', { issue_ids: [issue.id], ...(field && field.value !== proposal.value ? { value: field.value } : {}) });
                    return 'Updating your store';
                }, { variant: 'primary' }),
                discard('Dismiss')));
        }

        if (fix.status === 'applied') {
            return tight(fix.proposal?.value ? text(fix.proposal.value) : null,
                fix.can_revert ? inline(action('Undo', async () => { await api('POST', `/seo-audit/issues/${issue.id}/revert`); return 'Undoing the change'; })) : null);
        }

        if (fix.status === 'failed' || fix.status === 'reverted') {
            return tight(fix.error ? text(fix.error, { tone: 'critical' }) : null, inline(suggest('Suggest again', true), discard('Dismiss')));
        }

        return null;
    }

    async function doctorIssue([code, page = '1']) {
        const [{ data }, issues] = await Promise.all([
            api('GET', '/seo-audit'),
            api('GET', '/seo-audit/issues' + query({ code, page })),
        ]);
        const group = data.groups.find((item) => item.code === code);
        const back = inline(goButton('Back to all problems', 'doctor'));
        if (!group) return { nodes: [back, section('Problem', text('This problem is no longer in the latest check.'))] };

        const ready = issues.data.filter((issue) => issue.fix?.status === 'ready').map((issue) => issue.id);
        const open = issues.data.filter((issue) => !issue.fix && issue.fix_via && issue.fix_via !== 'product_seo').map((issue) => issue.id);

        return {
            poll: issues.data.some((issue) => ['generating', 'applying'].includes(issue.fix?.status) || issue.advice?.status === 'generating'),
            nodes: [
                back,
                section(group.title,
                    inline(badge(SEVERITIES[group.severity]), el('s-text', {}, `Found ${plural(group.count, 'time')}`)),
                    text(group.description), group.how ? muted(group.how) : null,
                    open.length > 1 || ready.length > 1 ? inline(
                        open.length > 1 ? action(`Suggest fixes for these ${open.length}, ${credits(group.credit_per_fix * open.length)}`, async () => {
                            await api('POST', '/seo-audit/fix', { issue_ids: open });
                            return 'Writing fixes';
                        }) : null,
                        ready.length > 1 ? action(`Apply all ${ready.length} to store`, async () => {
                            await api('POST', '/seo-audit/apply', { issue_ids: ready });
                            return 'Updating your store';
                        }, { variant: 'primary' }) : null) : null),
                ...issues.data.map((issue) => el('s-section', {}, stack(
                    inline(issue.url ? external(issue.url, path(issue.url)) : strong('Whole store'), issue.fix ? badge(FIX_STATES[issue.fix.status] ?? [issue.fix.status, 'neutral']) : null),
                    issue.page_title ? muted(issue.page_title) : null,
                    fixBlock(issue, group),
                    adviceBlock(issue, data.advice_credit)))),
                pager(issues.meta.current_page, issues.meta.last_page, (next) => go(`doctor/${code}/${next}`)),
            ],
        };
    }

    // ---------- Collections and products: choose → write → review → publish ----------

    const SEO_STATES = {
        pending: ['Waiting', 'neutral'], analyzing: ['Being written', 'info'], ready: ['Ready for review', 'caution'],
        approved: ['Publishing', 'info'], published: ['Published', 'success'], skipped: ['Nothing to improve', 'success'], failed: ['Failed', 'critical'],
    };
    const FIELD_LABELS = {
        intro: 'Introduction', description: 'Description', short_description: 'Short description', category_link: 'Link to its collection',
        attributes: 'Specifications', tags: 'Tags', faq: 'Questions and answers', image_alts: 'Image alt text', seo_title: 'SEO title', meta_description: 'Meta description',
    };
    const LIMITS = { intro: 600, seo_title: 120, meta_description: 400, products: { seo_title: 70, meta_description: 160 } };

    const KINDS = {
        collections: {
            one: 'collection', many: 'collections', ids: 'term_ids', item: (row) => row.term,
            filters: [['all', 'All'], ['no_text', 'With little or no text'], ['has_text', 'With text'], ['optimized', 'Improved by Sevof']],
            sorts: [['items', 'Most products'], ['name', 'Name']],
            headings: ['Collection', 'Status', 'Products', 'Text'],
            cells: (row) => [plural(row.items_count, 'product'), plural(row.description_words, 'word')],
            status: (row) => (row.in_progress ? ['In progress', 'info'] : row.published ? ['Improved', 'success'] : null),
        },
        products: {
            one: 'product', many: 'products', ids: 'product_ids', item: (row) => row.product,
            filters: [['all', 'All'], ['not_optimized', 'Not improved yet'], ['in_progress', 'In progress'], ['optimized', 'Improved by Sevof']],
            sorts: [['newest', 'Newest'], ['name', 'Name'], ['price_desc', 'Highest price']],
            headings: ['Product', 'Status', 'Price'],
            cells: (row) => [row.price != null ? `${number(row.price)} ${row.currency ?? ''}`.trim() : ''],
            status: (row) => ({ in_progress: ['In progress', 'info'], optimized: ['Improved', 'success'] })[row.seo_status] ?? null,
        },
    };
    const lists = Object.fromEntries(Object.entries(KINDS).map(([name, kind]) =>
        [name, { search: '', filter: 'all', sort: kind.sorts[0][0], page: 1, chosen: new Set(), prompt: '', link: '' }]));

    const isSending = (row) => row.wp_sync_status === 'syncing' || (row.status === 'approved' && row.wp_sync_status !== 'failed');

    function seoState(row) {
        if (row.wp_sync_status === 'failed' && row.status !== 'published') return ['Publishing failed', 'critical'];
        return SEO_STATES[row.status] ?? [row.status, 'neutral'];
    }

    const seoList = (name) => async () => {
        const kind = KINDS[name];
        const state = lists[name];
        const [catalog, results] = await Promise.all([
            api('GET', `/${name}/catalog` + query({ search: state.search, filter: state.filter, sort: state.sort, page: state.page })),
            api('GET', `/${name}`),
        ]);
        const sync = name === 'products' ? (await api('GET', '/products/catalog/sync')).data : catalog.sync;
        const syncing = sync.running || sync.state === 'running';
        const limits = catalog.limits;
        const change = (values) => { Object.assign(state, { page: 1 }, values); load(); };

        const write = action('', async () => {
            await api('POST', `/${name}`, { [kind.ids]: [...state.chosen], ...(state.chosen.size === 1 && state.prompt.trim() ? { custom_prompt: state.prompt.trim() } : {}) });
            state.chosen.clear();
            state.prompt = '';
            return 'Writing started';
        }, { variant: 'primary' });
        const prompt = el('s-text-field', { label: 'Instructions for Sevof (optional)', value: state.prompt, maxLength: 1000, details: 'For example: mention our 30-day returns.' });
        prompt.addEventListener('input', () => { state.prompt = prompt.value; });
        const promptBox = el('div', {}, prompt);
        const updateChosen = () => {
            const count = state.chosen.size;
            write.textContent = count ? `Write SEO text for ${plural(count, kind.one)}` : `Choose ${kind.many} below`;
            write.disabled = !count || count > limits.max_selectable;
            promptBox.hidden = count !== 1;
        };
        updateChosen();

        const rows = catalog.data.map((row) => {
            const busy = kind.status(row)?.[0] === 'In progress';
            const box = el('s-checkbox', { accessibilityLabel: `Choose ${row.name}`, checked: state.chosen.has(row.id), disabled: busy });
            box.addEventListener('change', () => { state.chosen[box.checked ? 'add' : 'delete'](row.id); updateChosen(); });
            const status = kind.status(row);
            return [el('s-stack', { direction: 'inline', gap: 'small', alignItems: 'center' }, box, el('s-box', { maxInlineSize: '320px' }, external(row.url, row.name))),
                status ? badge(status) : '', ...kind.cells(row)];
        });

        const link = el('s-text-field', { label: 'Collection link', value: state.link, placeholder: '/collections/summer' });
        link.addEventListener('input', () => { state.link = link.value; });

        return {
            poll: syncing || results.data.some((row) => ['pending', 'analyzing'].includes(row.status) || isSending(row)),
            nodes: [
                catalog.unavailable_reason ? banner('warning', 'Not available', catalog.unavailable_reason) : null,
                results.data.length ? el('s-section', { heading: 'Suggestions', padding: 'none' }, table([kind.headings[0], 'Status', 'Action'], results.data.map((row) => {
                    const item = kind.item(row);
                    const problem = row.error ?? row.publish_error;
                    return [
                        wrap(strong(item.name ?? 'Deleted'), problem ? text(problem, { tone: 'critical' }) : null),
                        badge(seoState(row)),
                        row.status === 'failed' ? action('Try again', async () => { await api('POST', `/${name}/${row.id}/retry`); return 'Writing started'; }, { accessibilityLabel: `Try ${item.name} again` })
                            : ['ready', 'approved', 'published'].includes(row.status) ? goButton(row.status === 'ready' ? 'Review' : 'Open', `${name}/${row.id}`, { accessibilityLabel: `Review ${item.name}` }) : null,
                    ];
                }))) : null,
                section(`Improve your ${kind.many}`,
                    text(`Choose ${kind.many} and Sevof writes better text for them. Nothing changes in your store until you review and publish it. Writing uses credit.`),
                    limits.is_free ? muted(`Your free plan covers ${plural(limits.remaining, `more ${kind.one}`, `more ${kind.many}`)}.`) : null,
                    promptBox, inline(write)),
                el('s-section', { heading: `Your ${kind.many}`, padding: 'none' },
                    el('s-box', { padding: 'base' }, stack(
                        search(`Search ${kind.many}`, state.search, (value) => change({ search: value })),
                        filters(select('Show', state.filter, kind.filters, (value) => change({ filter: value })),
                            select('Sort by', state.sort, kind.sorts, (value) => change({ sort: value })),
                            action(syncing ? 'Reading from Shopify' : 'Update from Shopify', async () => { await api('POST', `/${name}/catalog/sync`); return 'Reading from Shopify'; }, { disabled: syncing })))),
                    rows.length ? table(kind.headings, rows)
                        : el('s-box', { padding: 'base' }, text(syncing ? `Reading your ${kind.many} from Shopify.` : `No ${kind.many} found. Update from Shopify to load them.`)),
                    el('s-box', { padding: 'base' }, pager(catalog.meta.current_page, catalog.meta.last_page, (page) => change({ page })))),
                name === 'products' && !limits.is_free ? section('Add a whole collection',
                    muted('Adds every active product of a collection to this list.'), link,
                    inline(action('Add products', async () => {
                        const response = await api('POST', '/products/catalog/import-collection', { url: state.link.trim() });
                        state.link = '';
                        return response.message;
                    }))) : null,
            ],
        };
    };

    /** An editor per field: node to show, read() for the edited value. */
    function fieldEditor(name, field, value, detail) {
        const label = FIELD_LABELS[field];
        const limits = { ...LIMITS, ...(LIMITS[name] ?? {}) };

        if (field === 'faq') {
            const pairs = value.map((item) => [el('s-text-field', { label: 'Question', value: item.question }), el('s-text-area', { label: 'Answer', value: item.answer, rows: 3 })]);
            return { node: stack(...pairs.map((pair) => tight(...pair))), read: () => pairs.map(([question, answer]) => ({ question: question.value, answer: answer.value })) };
        }
        if (field === 'image_alts') {
            const images = Object.fromEntries((detail.current.images ?? []).map((image) => [image.id, image.src ?? image.url]));
            const inputs = value.map((image) => [image.id, el('s-text-field', { label: 'Alt text', value: image.alt, maxLength: 125 })]);
            return {
                node: stack(...inputs.map(([id, input]) => el('s-grid', { gridTemplateColumns: 'auto 1fr', gap: 'base', alignItems: 'center' },
                    webUrl(images[id]) ? el('s-thumbnail', { src: images[id], alt: '', size: 'small' }) : el('s-text', {}, `Image ${id}`), input))),
                read: () => inputs.map(([id, input]) => ({ id, alt: input.value })),
            };
        }
        if (field === 'tags') {
            const input = el('s-text-field', { label: 'New tags, separated by commas', value: value.join(', ') });
            return { node: input, read: () => input.value.split(',').map((tag) => tag.trim()).filter(Boolean) };
        }
        if (field === 'description') {
            const input = el('s-text-area', { label: 'Text as HTML', value, rows: 12 });
            const box = el('div', { hidden: true }, input);
            const frame = el('div', {}, preview(value, 'Suggested description'));
            const button = el('s-button', { variant: 'tertiary', onclick: () => {
                box.hidden = !box.hidden;
                frame.hidden = !box.hidden;
                if (box.hidden) frame.replaceChildren(preview(input.value, 'Suggested description'));
                button.textContent = box.hidden ? 'Edit HTML' : 'Show preview';
            } }, 'Edit HTML');
            return { node: tight(frame, box, inline(button)), read: () => input.value };
        }
        if (field === 'category_link') return { node: external(value.url, value.name ?? value.url), read: null };
        if (field === 'attributes') return { node: el('s-unordered-list', {}, ...value.map((item) => el('s-list-item', {}, `${item.name}: ${item.value}`))), read: null };

        const input = el(field === 'seo_title' ? 's-text-field' : 's-text-area', { label, labelAccessibilityVisibility: 'exclusive', value, maxLength: limits[field] ?? 1000, rows: field === 'seo_title' ? null : 3 });
        return { node: input, read: () => input.value };
    }

    function currentValue(field, detail) {
        const current = detail.current;
        if (field === 'description') return current.description ? preview(current.description, 'Current description') : muted('Empty');
        if (field === 'tags') return valueOrEmpty((current.tags ?? []).join(', '));
        if (field in current) return valueOrEmpty(current[field]);
        return null;
    }

    const seoReview = (name) => async ([id]) => {
        const kind = KINDS[name];
        const { data } = await api('GET', `/${name}/${id}`);
        const listed = data.term ?? data.product;
        const back = inline(goButton(`Back to ${kind.many}`, name));
        const proposed = data.proposed ?? {};
        const editable = ['ready', 'approved'].includes(data.status) && !isSending(data);
        // Shopify has no focus keyword, so it is not offered here.
        const fields = Object.keys(FIELD_LABELS).filter((field) => (Array.isArray(proposed[field]) ? proposed[field].length : proposed[field]));

        const editors = fields.map((field) => {
            const editor = fieldEditor(name, field, proposed[field], data);
            const before = JSON.stringify(proposed[field]);
            const box = el('s-checkbox', { label: 'Publish this', checked: true });
            const now = currentValue(field, data);
            return { field, box, changed: () => editor.read && JSON.stringify(editor.read()) !== before, read: editor.read,
                node: section(FIELD_LABELS[field], editable ? box : null, now ? compare(now, editor.node) : editor.node) };
        });

        const save = async () => {
            const changes = Object.fromEntries(editors.filter((editor) => editor.changed()).map((editor) => [editor.field, editor.read()]));
            if (Object.keys(changes).length) await api('PATCH', `/${name}/${id}`, changes);
            return Object.keys(changes).length;
        };

        const problem = data.publish_error ?? data.error;
        return {
            poll: ['pending', 'analyzing'].includes(data.status) || isSending(data),
            nodes: [
                back,
                section(listed?.name ?? `Review ${kind.one}`, inline(badge(seoState(data)), listed?.url ? external(listed.url, 'View in store') : null),
                    problem ? banner('critical', 'Something went wrong', problem) : null,
                    proposed.unproven_numbers?.length ? banner('warning', 'Check these numbers', `Sevof couldn’t confirm them for this product: ${proposed.unproven_numbers.join(', ')}.`) : null,
                    editable && fields.includes('description') ? muted('Publishing the description replaces the text that’s in your store now.') : null),
                ...editors.map((editor) => editor.node),
                editable && fields.length ? el('s-section', {}, inline(
                    action('Publish to store', async () => {
                        const chosen = editors.filter((editor) => editor.box.checked).map((editor) => editor.field);
                        if (!chosen.length) throw new Error('Choose at least one part to publish.');
                        await save();
                        await api('POST', `/${name}/${id}/approve`, { fields: chosen });
                        return 'Publishing started';
                    }, { variant: 'primary' }),
                    action('Save for later', async () => (await save() ? 'Saved' : 'Nothing changed')))) : null,
            ],
        };
    };

    // ---------- Past articles ----------

    const UPDATE_STATES = {
        queued: ['Waiting', 'neutral'], generating: ['Being updated', 'info'], ready: ['Ready for review', 'caution'], applying: ['Updating Shopify', 'info'],
        applied: ['Updated', 'success'], reverted: ['Undone', 'neutral'], discarded: ['Dismissed', 'neutral'], failed: ['Failed', 'critical'],
    };
    const pastState = { search: '', filter: 'all', page: 1, instructions: {} };
    const estimates = {};

    async function past() {
        const data = await api('GET', '/past-articles' + query({ search: pastState.search, filter: pastState.filter, page: pastState.page }));
        const change = (values) => { Object.assign(pastState, { page: 1 }, values); load(); };
        const syncing = ['queued', 'syncing'].includes(data.sync?.status);
        const label = (name, key) => [key, `${name} (${number(data.counts[key])})`];
        data.items.forEach((item) => { estimates[item.id] = item.estimate; });

        return {
            poll: syncing || data.items.some((item) => ['queued', 'generating', 'applying'].includes(item.refresh?.status)),
            nodes: [
                data.sync?.status === 'failed' ? banner('critical', 'Your articles couldn’t be read', data.sync.error) : null,
                section('Bring older articles up to date',
                    text('Sevof finds blog articles in your store that are outdated or missing something, and rewrites only the parts that need it. You review each update you start here before it goes live.'),
                    data.search_console_connected ? null : muted('Connect Google Search Console in Sevof to also see which articles are losing visitors.')),
                el('s-section', { heading: 'Your articles', padding: 'none' },
                    el('s-box', { padding: 'base' }, stack(
                        search('Search articles', pastState.search, (value) => change({ search: value })),
                        filters(select('Show', pastState.filter, [label('All', 'all'), label('Needs an update', 'needs_update'), label('Can win more visitors', 'opportunity'), label('Updated by Sevof', 'updated'), label('Can’t be edited', 'not_editable')],
                            (value) => change({ filter: value })),
                        action(syncing ? 'Reading from Shopify' : 'Update from Shopify', async () => { await api('POST', '/past-articles/sync'); return 'Reading from Shopify'; }, { disabled: syncing })))),
                    data.items.length ? table(['Article', 'Status', 'Google visitors', 'Action'], data.items.map((item) => [
                        wrap(external(item.url, item.title), item.published_at ? muted(`Published ${date(item.published_at)}`) : null,
                            item.editable ? null : muted(item.not_editable_message),
                            item.issues.length ? muted(item.issues.map((issue) => issue.label).join(', ')) : null,
                            item.refresh?.status === 'failed' && item.refresh.error ? text(item.refresh.error, { tone: 'critical' }) : null),
                        item.refresh && item.refresh.status !== 'discarded' ? badge(UPDATE_STATES[item.refresh.status] ?? [item.refresh.status, 'neutral'])
                            : item.needs_update ? badge(['Needs an update', 'warning']) : '',
                        item.gsc ? number(item.gsc.clicks) : '',
                        ['queued', 'generating', 'ready', 'applying', 'applied'].includes(item.refresh?.status) ? goButton(item.refresh.status === 'ready' ? 'Review' : 'Open', `past/update/${item.refresh.id}`, { accessibilityLabel: `Review ${item.title}` })
                            : item.editable ? goButton('Update', `past/article/${item.id}`, { accessibilityLabel: `Update ${item.title}` }) : null,
                    ])) : el('s-box', { padding: 'base' }, text(syncing ? 'Reading your articles from Shopify.' : 'No articles found.')),
                    el('s-box', { padding: 'base' }, pager(data.page, data.pages, (page) => change({ page })))),
            ],
        };
    }

    async function pastArticle([id]) {
        const { data } = await api('GET', `/past-articles/${id}`);
        const field = el('s-text-area', { label: 'Instructions for Sevof (optional)', value: pastState.instructions[id] ?? '', maxLength: 1000, rows: 3 });
        field.addEventListener('input', () => { pastState.instructions[id] = field.value; });
        const estimate = estimates[id];

        return { nodes: [
            inline(goButton('Back to past articles', 'past')),
            section(data.title, external(data.url, 'View in store'),
                data.issues.length ? el('s-unordered-list', {}, ...data.issues.map((issue) => el('s-list-item', {}, `${issue.label}: ${issue.detail}`))) : text('Sevof found no clear problems, but it can still refresh the text.')),
            data.editable ? section('Update this article', field,
                muted('Nothing changes in your store until you review the update.' + (estimate ? ` It uses about ${number(estimate.min)} to ${number(estimate.max)} credits.` : ' It uses credit.')),
                inline(action('Write the update', async () => {
                    const response = await api('POST', `/past-articles/${id}/refresh`, { instructions: field.value ?? '' });
                    delete pastState.instructions[id];
                    go(`past/update/${response.data.id}`);
                    return 'Writing the update';
                }, { variant: 'primary' }))) : banner('warning', 'This article can’t be edited', data.not_editable_message),
        ] };
    }

    async function pastUpdate([id]) {
        const { data } = await api('GET', `/article-updates/${id}`);
        const back = inline(goButton('Back to past articles', 'past'));
        const meta = ['meta_title', 'meta_description'].filter((key) => data.meta.after?.[key]);
        const keep = el('s-checkbox', { label: 'Keep my current SEO title and meta description' });
        const act = (name, label, message, props) => action(label, async () => {
            await api('POST', `/article-updates/${id}/${name}`, name === 'apply' ? { keep_meta: keep.checked } : undefined);
            return message;
        }, props);
        const busy = ['queued', 'generating', 'applying'].includes(data.status);

        return {
            poll: busy,
            nodes: [
                back,
                section(data.article_title ?? 'Article update', inline(badge(UPDATE_STATES[data.status] ?? [data.status, 'neutral'])),
                    data.error ? banner('critical', 'Something went wrong', data.error) : null,
                    busy ? text(data.status === 'applying' ? 'Updating the article in your store.' : 'Sevof is reading and rewriting the article. This takes a few minutes; you can leave this page.') : null,
                    data.summary ? text(data.summary) : null,
                    data.status === 'ready' ? stack(meta.length ? keep : null,
                        inline(act('apply', 'Apply to store', 'Updating your store', { variant: 'primary' }), act('discard', 'Dismiss', 'Dismissed'))) : null,
                    data.status === 'applied' ? inline(act('revert', 'Undo this update', 'Undoing the update')) : null),
                ...meta.map((key) => section(FIELD_LABELS[key === 'meta_title' ? 'seo_title' : key], compare(valueOrEmpty(data.meta.before?.[key]), text(data.meta.after[key])))),
                ...data.edits.map((edit) => section(edit.section || 'Article text', edit.why ? muted(edit.why) : null,
                    edit.before ? compare(preview(edit.before, 'Current text'), preview(edit.after, 'New text')) : tight(el('s-text', { color: 'subdued' }, 'Added'), preview(edit.after, 'New text')))),
            ],
        };
    }

    // ---------- Automation ----------

    async function automation() {
        const [{ data: settings }, { data: topics }, { data: words }] = await Promise.all([api('GET', '/automation'), api('GET', '/topics'), api('GET', '/keywords')]);
        const toggle = (key, label, details) => { const node = el('s-switch', { label, details, checked: Boolean(settings[key]) }); return { key, node, read: () => node.checked }; };
        const count = (key, label, min, max, details) => { const node = el('s-number-field', { label, details, min, max, value: settings[key] ?? '' }); return { key, node, read: () => (node.value === '' ? null : Number(node.value)) }; };
        const area = (key, label, maxLength, details) => { const node = el('s-text-area', { label, details, maxLength, rows: 3, value: settings[key] ?? '' }); return { key, node, read: () => node.value || null }; };

        const writing = [
            toggle('agent_enabled', 'Write new articles automatically'),
            count('daily_article_limit', 'Articles each time', 1, 20),
            count('publish_interval_days', 'Days between runs', 1, 30),
            toggle('require_idea_approval', 'Ask me to approve topics first'),
            toggle('image_generation_enabled', 'Add images to articles'),
            area('article_user_prompt', 'Instructions for new articles', 2000, 'For example: use a friendly tone and mention free shipping.'),
        ];
        const updating = [
            toggle('refresh_enabled', 'Update older articles automatically'),
            toggle('refresh_show_updated_date', 'Show the update date in updated articles'),
            area('refresh_instructions', 'Instructions for updates', 3000),
        ];
        const saveButton = (fields) => inline(action('Save', async () => {
            // Empty numbers keep their current value: the schedule needs one.
            const values = Object.fromEntries(fields.map((field) => [field.key, field.read()]).filter(([key, value]) => String(value ?? '') !== String(settings[key] ?? '') && !(value === null && typeof settings[key] === 'number')));
            if (!Object.keys(values).length) return 'Nothing changed';
            await api('PATCH', '/automation', values);
            return 'Saved';
        }, { variant: 'primary' }));

        const waiting = topics.filter((topic) => topic.awaiting_approval && !topic.has_article);
        const decide = (topic, approve) => action(approve ? 'Approve' : 'Skip', async () => {
            await api('PATCH', `/topics/${topic.id}`, { autopilot_excluded: !approve });
            return approve ? 'Topic approved' : 'Topic skipped';
        }, { accessibilityLabel: `${approve ? 'Approve' : 'Skip'} ${topic.title}`, variant: approve ? 'secondary' : 'tertiary' });
        const newWords = el('s-text-area', { label: 'Add keywords, one per line', rows: 3 });

        return { nodes: [
            section('New articles', ...writing.map((field) => field.node),
                muted(settings.default_publish_status === 'publish' ? 'Finished articles go live. You can change this under Auto-publish in the overview.' : 'Finished articles are saved as drafts. You can change this under Auto-publish in the overview.'),
                saveButton(writing)),
            settings.require_idea_approval || waiting.length ? section('Topics waiting for you',
                ...(waiting.length ? waiting.slice(0, 30).map((topic) => el('s-grid', { gridTemplateColumns: '1fr auto', gap: 'base', alignItems: 'center' },
                    tight(strong(topic.title), topic.meta_description ? muted(topic.meta_description) : null), inline(decide(topic, true), decide(topic, false))))
                    : [text('No topics are waiting.')])) : null,
            section('Older articles', ...updating.map((field) => field.node),
                muted(settings.default_publish_status === 'publish' ? 'Automatic updates go live without approval.' : 'Automatic updates wait for you under Past articles.'),
                saveButton(updating)),
            section('Your keywords', text('Sevof writes about these before its own ideas.'), newWords,
                inline(action('Add keywords', async () => {
                    const keywords = (newWords.value ?? '').split('\n').map((word) => word.trim()).filter(Boolean);
                    if (!keywords.length) throw new Error('Enter at least one keyword.');
                    return (await api('POST', '/keywords', { keywords })).message;
                })),
                words.keywords.length ? table(['Keyword', 'Status', 'Action'], words.keywords.map((word) => [
                    word.keyword, word.used ? badge(['Used', 'success']) : badge(['Waiting', 'neutral']),
                    action('Delete', async () => (await api('DELETE', `/keywords/${word.id}`)).message, { variant: 'tertiary', tone: 'critical', accessibilityLabel: `Delete ${word.keyword}` }),
                ])) : null),
        ] };
    }

    // ---------- Navigation ----------

    const SCREENS = [
        ['', 'Overview', overview],
        ['doctor', 'SEO Doctor', (args) => (args.length ? doctorIssue(args) : doctor())],
        ['collections', 'Collections', (args) => (args.length ? seoReview('collections')(args) : seoList('collections')())],
        ['products', 'Products', (args) => (args.length ? seoReview('products')(args) : seoList('products')())],
        ['past', 'Past articles', ([kind, ...args]) => (kind === 'article' ? pastArticle(args) : kind === 'update' ? pastUpdate(args) : past())],
        ['automation', 'Automation', automation],
    ];

    const currentRoute = () => location.hash.replace(/^#\/?/, '');

    function navigation(active) {
        return el('nav', { 'aria-label': 'Sevof' }, inline(...SCREENS.map(([name, label]) =>
            goButton(label, name, { variant: name === active ? 'primary' : 'tertiary', accessibilityLabel: name === active ? `${label}, current page` : null }))));
    }

    /** A background refresh must not wipe what the merchant is typing or has just changed. */
    let edited = false;
    root.addEventListener('input', () => { edited = true; });
    root.addEventListener('change', () => { edited = true; });

    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(() => (document.hidden || edited ? schedule() : load(true)), POLL_MS);
    }

    async function load(background = false) {
        const mine = ++requestNo;
        const route = currentRoute();
        const [name, ...args] = route.split('/').map(decodeURIComponent);
        const [key, , screen] = SCREENS.find(([item]) => item === name) ?? SCREENS[0];
        clearTimeout(timer);

        if (route !== shownRoute) {
            shownRoute = route;
            root.replaceChildren(stack(navigation(key), el('s-section', {}, el('s-spinner', { accessibilityLabel: 'Loading', size: 'large' }))));
            window.scrollTo(0, 0);
        }

        try {
            const { nodes, poll, bare } = await screen(args);
            if (mine !== requestNo || (background && edited)) return background && mine === requestNo ? schedule() : undefined;
            edited = false;
            root.replaceChildren(stack(bare ? null : navigation(key), ...nodes));
            if (poll) schedule();
        } catch (error) {
            if (mine !== requestNo) return;
            if (error.code === 'not_connected' && key) return go('');
            if (background) return schedule();
            root.replaceChildren(stack(navigation(key), banner('critical', 'This page couldn’t load', error.message,
                el('s-button', { slot: 'secondary-actions', onclick: () => load() }, 'Try again'))));
        }
    }

    // Coming back from connecting the store or from Sevof: show the current state.
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !edited) load(true); });
    window.addEventListener('hashchange', () => load());
    load();
})();
