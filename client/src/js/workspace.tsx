import { useEffect, useLayoutEffect, useState, useSyncExternalStore } from 'react';
import { flushSync } from 'react-dom';
import { createRoot } from 'react-dom/client';
import {
    AccountLinksProvider, ActivationJourney, captureActivation, createAccountSession,
    discardActivationFragment, LoginPage, takeActivation, useAccountSession, useAuthority,
    type AccountSession, type ApiConfiguration, type ResolveAccountLink,
} from '@fight-systems/react-foundation/account';
import { BrandProvider, Button, ContentState, Notice } from '@fight-systems/react-foundation/controls';
import '@fight-systems/react-foundation/styles.css';
import '../css/app.css';

const runtime: ApiConfiguration = { schemaVersion: 2, apiBasePath: '/api/v1' };
const brand = { name: 'Fight Laravel Starter' };
captureActivation(window, location, history);
const invitation = takeActivation(window);
const resolve: ResolveAccountLink = (destination) => {
    if (destination === 'signIn') return { href: '/login', requirements: [{ kind: 'public' }] };
    const href = destination === 'home' ? '/workspace' : destination === 'account' ? '/account' : null;
    return href ? { href, requirements: [{ kind: 'authenticated' }] } : null;
};
const createSession = () => createAccountSession(runtime, () => ({ clear() {}, dispose() {} }));

function navigate(href: string, replace = false) {
    if (href === location.pathname + location.search) return;
    if (replace) history.replaceState(null, '', href);
    else history.pushState(null, '', href);
    window.dispatchEvent(new PopStateEvent('popstate'));
}

function SessionPages({ path }: { path: string }) {
    const { session, retired } = useAccountSession(createSession);
    if (retired) return <ContentState kind="error" title="Workspace closed" message="Reload to check your session." onRetry={() => location.reload()} />;
    if (!session) return <ContentState kind="loading" title="Opening workspace" message="Checking your session." />;
    return <SessionView path={path} session={session} />;
}

function SessionView({ path, session }: { path: string; session: AccountSession }) {
    const state = useSyncExternalStore(session.coordinator.subscribe, session.coordinator.getSnapshot);
    const authority = useAuthority(session.authority);
    const [signingOut, setSigningOut] = useState(false);
    const principal = authority.status === 'authenticated' ? authority.principal : null;
    useEffect(() => {
        if (state.status === 'authenticated' && principal && path === '/login') navigate('/workspace', true);
    }, [state.status, principal, path]);

    if (state.status === 'logout') {
        return <ContentState kind="loading" title="Signing out" message="Ending this browser session." />;
    }
    if (state.status === 'unknown' || state.status === 'restoring' ||
        (state.status === 'authenticated' && ['loading', 'unknown', 'stale'].includes(authority.status))) {
        return <ContentState kind="loading" title="Checking your session" message="Please wait." />;
    }
    if (state.status === 'conflict' || state.status === 'network-degraded' ||
        (state.status === 'authenticated' && !principal)) {
        return <ContentState kind="error" title="Session not confirmed" message="We couldn’t verify your current access." onRetry={() => {
            if (state.status === 'authenticated') void session.authority.load();
            else void session.coordinator.restore();
        }} />;
    }
    if (state.status !== 'authenticated' || !principal) {
        return <>
            {state.signOutUnconfirmed && <Notice tone="warning" title="Sign-out not confirmed">This page cleared your access. The server did not confirm that the session ended.</Notice>}
            <LoginPage service={session.coordinator} schemas={session.schemas} />
        </>;
    }
    return <section className="workspace-card">
        <h1>{path === '/account' ? 'Your account' : 'Workspace'}</h1>
        <p>Signed in as <strong>{principal.email}</strong>.</p>
        {path === '/account' && <p>Roles: {principal.roles.length ? principal.roles.join(', ') : 'None assigned'}</p>}
        <Button className="btn btn-outline-danger" busy={signingOut} busyLabel="Signing out…" onClick={() => {
            setSigningOut(true);
            void session.coordinator.logout().finally(() => setSigningOut(false));
        }}>Sign out</Button>
    </section>;
}

const isAccountPath = (path: string) => ['/login', '/workspace', '/account'].includes(path);

function Workspace() {
    const [{ path, keepSession }, setRoute] = useState(() => ({ path: location.pathname, keepSession: isAccountPath(location.pathname) }));
    const [activationRetired, setActivationRetired] = useState(false);
    useLayoutEffect(() => {
        const retireReplacedInvitation = () => {
            if (!discardActivationFragment(window, location, history)) return false;
            invitation.clear();
            return true;
        };
        if (retireReplacedInvitation()) setActivationRetired(true);
        const sync = () => {
            if (retireReplacedInvitation()) {
                flushSync(() => setActivationRetired(true));
            }
            const next = location.pathname;
            setRoute((previous) => ({ path: next, keepSession: next !== '/activate' && (previous.keepSession || isAccountPath(next)) }));
        };
        const follow = (event: MouseEvent) => {
            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
            if (!(link instanceof HTMLAnchorElement) || link.target || link.download || link.hash || link.origin !== location.origin) return;
            event.preventDefault();
            navigate(link.pathname + link.search);
        };
        window.addEventListener('popstate', sync);
        window.addEventListener('hashchange', sync);
        document.addEventListener('click', follow);
        return () => {
            window.removeEventListener('popstate', sync);
            window.removeEventListener('hashchange', sync);
            document.removeEventListener('click', follow);
        };
    }, []);
    useEffect(() => {
        document.title = `${({ '/activate': 'Activate invitation', '/login': 'Sign in', '/account': 'Your account', '/workspace': 'Workspace' } as Record<string, string>)[path] ?? 'Home'} · ${brand.name}`;
        document.querySelector<HTMLElement>('main')?.focus();
    }, [path, activationRetired]);
    const account = isAccountPath(path);
    return <BrandProvider brand={brand}><AccountLinksProvider resolve={resolve}>
        <a className="visually-hidden-focusable" href="#main-content">Skip to content</a>
        <header className="workspace-header">
            <a className="workspace-brand" href="/">{brand.name}</a>
            <nav aria-label="Workspace navigation">
                <a href="/workspace" aria-current={path === '/workspace' ? 'page' : undefined}>Workspace</a>
                <a href="/account" aria-current={path === '/account' ? 'page' : undefined}>Account</a>
            </nav>
        </header>
        <main id="main-content" tabIndex={-1}>
            {path === '/activate' ? (activationRetired ?
                <ContentState kind="error" title="Open your invitation in a new tab" message="For your security, this page no longer holds an invitation." /> :
                <ActivationJourney runtime={runtime} credential={invitation} />) : <>
                {path === '/' && <section className="workspace-card"><h1>Hello, Fight Laravel Starter</h1><p>The Laravel full-stack foundation is running.</p><a href="/workspace">Open workspace</a></section>}
                {path !== '/' && !account && <section className="workspace-card"><h1>Page not found</h1><a href="/">Return home</a></section>}
                {keepSession && <div hidden={!account}><SessionPages path={path} /></div>}
            </>}
        </main>
    </AccountLinksProvider></BrandProvider>;
}

const root = document.getElementById('workspace-root');
if (root) createRoot(root).render(<Workspace />);
