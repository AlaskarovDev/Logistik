// Replaces Filament's native "Leave site?" browser dialog with a styled in-app modal. No native
// beforeunload dialog is ever shown (product rule: no browser alert-style popups); Filament still
// tracks dirty state ($wire.data vs savedDataHash), we only change how it is surfaced.
(() => {
    const checkers = new Set()
    let bypass = false

    const isDirty = () => !bypass && [...checkers].some((check) => {
        try { return check() } catch (e) { return false }
    })

    const register = (check, $wire) => {
        checkers.add(check)
        $wire.__instance.addCleanup(() => checkers.delete(check))
    }

    const dataAlert = ({ $wire }) => register(() =>
        !$wire?.__instance?.effects?.redirect
        && window.jsMd5(JSON.stringify($wire.data).replace(/\\/g, '')) !== $wire.savedDataHash, $wire)

    const actionAlert = ({ resolveLivewireComponentUsing, $wire }) => register(() =>
        typeof resolveLivewireComponentUsing() !== 'undefined'
        && !$wire?.__instance?.effects?.redirect
        && ($wire.mountedActions ?? []).some((a) => a.hasUnsavedChangesAlert ?? true), $wire)

    // Install over Filament's versions (which add a native beforeunload dialog), again right before
    // Livewire boots in case Filament's bundle was evaluated after this file.
    const install = () => {
        window.setUpFilamentUnsavedDataChangesAlert = dataAlert
        window.setUpFilamentSpaModeUnsavedDataChangesAlert = dataAlert
        window.setUpFilamentUnsavedActionChangesAlert = actionAlert
    }
    install()
    document.addEventListener('livewire:init', install)
    document.addEventListener('DOMContentLoaded', install)

    const text = () => {
        const el = document.getElementById('qsl-unsaved-i18n')

        return el ? JSON.parse(el.textContent) : {}
    }

    const confirmLeave = () => new Promise((resolve) => {
        const t = text()
        const dark = document.documentElement.classList.contains('dark')
        const c = dark
            ? { bg: '#18181b', border: 'rgba(255,255,255,.1)', fg: '#f4f4f5', muted: '#a1a1aa', btn: '#27272a' }
            : { bg: '#ffffff', border: 'rgba(0,0,0,.08)', fg: '#18181b', muted: '#52525b', btn: '#f4f4f5' }

        const overlay = document.createElement('div')
        overlay.setAttribute('role', 'dialog')
        overlay.setAttribute('aria-modal', 'true')
        overlay.style.cssText = 'position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;'
            + 'justify-content:center;padding:16px;background:rgba(9,9,11,.6);backdrop-filter:blur(2px)'
        overlay.innerHTML = `
            <div style="width:100%;max-width:26rem;background:${c.bg};color:${c.fg};border:1px solid ${c.border};
                border-radius:12px;box-shadow:0 20px 50px rgba(0,0,0,.35);padding:24px;text-align:center;font-family:inherit">
                <div style="margin:0 auto 16px;width:48px;height:48px;border-radius:9999px;display:flex;align-items:center;
                    justify-content:center;background:rgba(245,158,11,.15);color:#f59e0b">
                    <svg width="24" height="24" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z"/>
                    </svg>
                </div>
                <h2 style="margin:0 0 8px;font-size:1.05rem;font-weight:600"></h2>
                <p style="margin:0 0 20px;font-size:.875rem;line-height:1.4;color:${c.muted}"></p>
                <div style="display:flex;gap:12px">
                    <button type="button" data-stay style="flex:1;padding:9px 12px;border-radius:8px;font-weight:600;
                        font-size:.875rem;cursor:pointer;background:${c.btn};color:${c.fg};border:1px solid ${c.border}"></button>
                    <button type="button" data-leave style="flex:1;padding:9px 12px;border-radius:8px;font-weight:600;
                        font-size:.875rem;cursor:pointer;background:#dc2626;color:#fff;border:1px solid #dc2626"></button>
                </div>
            </div>`
        overlay.querySelector('h2').textContent = t.title ?? 'Unsaved changes'
        overlay.querySelector('p').textContent = t.body ?? 'Leave this page?'
        overlay.querySelector('[data-stay]').textContent = t.stay ?? 'Stay'
        overlay.querySelector('[data-leave]').textContent = t.leave ?? 'Leave'

        const close = (result) => {
            document.removeEventListener('keydown', onKey, true)
            overlay.remove()
            resolve(result)
        }
        const onKey = (e) => { if (e.key === 'Escape') { e.preventDefault(); close(false) } }

        overlay.addEventListener('click', (e) => { if (e.target === overlay) close(false) })
        overlay.querySelector('[data-stay]').addEventListener('click', () => close(false))
        overlay.querySelector('[data-leave]').addEventListener('click', () => close(true))
        document.addEventListener('keydown', onKey, true)
        document.body.appendChild(overlay)
        overlay.querySelector('[data-stay]').focus()
    })

    document.addEventListener('click', async (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return
        }

        const link = event.target.closest?.('a[href]')
        if (!link || (link.target && link.target !== '_self') || link.hasAttribute('download')) {
            return
        }

        const url = new URL(link.href, location.href)
        if (url.origin !== location.origin || (url.pathname === location.pathname && url.hash)) {
            return
        }

        if (!isDirty()) {
            return
        }

        event.preventDefault()
        event.stopImmediatePropagation()

        if (await confirmLeave()) {
            bypass = true
            location.href = url.href
        }
    }, true)
})()
