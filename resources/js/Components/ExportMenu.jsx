import { Menu, Transition } from '@headlessui/react';
import { Fragment } from 'react';

/**
 * One "Exporter ▾" button for a set of downloads, instead of a row of equal buttons.
 * items: [{ key, label, hint?, href }] — each opens in a new tab (the file downloads);
 * `busyKey` is the key being generated (the button reads "Génération…" meanwhile).
 * On a phone the list is a sheet at the bottom of the screen (fixed, full width), so it never
 * runs off the edge whatever the button's place in its card; from `sm` up, a dropdown.
 */
export default function ExportMenu({ items, busyKey = null, onDownload = () => {}, size = 'md', align = 'right', title = 'Exporter' }) {
    const visibles = items.filter(Boolean);
    if (visibles.length === 0) return null;
    const occupe = visibles.some(i => i.key === busyKey);
    const taille = size === 'sm' ? 'min-h-[40px] px-3 py-2 text-xs' : 'min-h-[44px] sm:min-h-0 px-4 py-2 text-sm';

    return (
        <Menu as="div" className="relative inline-block text-left">
            {({ open }) => (
                <>
                    <Menu.Button className={`inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white font-bold text-gray-700 hover:bg-gray-50 ${taille}`}>
                        <svg className="w-4 h-4 text-green-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
                        {occupe ? 'Génération…' : 'Exporter'}
                        <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 9l-7 7-7-7" /></svg>
                    </Menu.Button>
                    {/* Phone: the page dims behind the sheet; a tap outside closes it (Headless UI). */}
                    {open && <div className="fixed inset-0 z-40 bg-black/30 sm:hidden" aria-hidden="true" />}
                    <Transition as={Fragment}
                        enter="transition ease-out duration-150" enterFrom="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95" enterTo="opacity-100 translate-y-0 sm:scale-100"
                        leave="transition ease-in duration-100" leaveFrom="opacity-100 translate-y-0 sm:scale-100" leaveTo="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95">
                        <Menu.Items className={`fixed inset-x-0 bottom-0 z-50 max-h-[75vh] overflow-y-auto rounded-t-2xl bg-white pb-[max(0.5rem,env(safe-area-inset-bottom))] shadow-2xl focus:outline-none
                            sm:absolute sm:inset-x-auto sm:bottom-auto sm:mt-2 sm:w-64 sm:max-h-none sm:overflow-visible sm:rounded-xl sm:pb-1 sm:pt-1 sm:shadow-lg sm:ring-1 sm:ring-black/5
                            ${align === 'left' ? 'sm:left-0 sm:origin-top-left' : 'sm:right-0 sm:origin-top-right'}`}>
                            <div className="sm:hidden flex items-center justify-between px-5 pt-3 pb-2 border-b border-gray-100">
                                <span className="text-sm font-black text-gray-900">{title}</span>
                                <span className="h-1 w-10 rounded-full bg-gray-300" aria-hidden="true" />
                            </div>
                            {visibles.map(item => (
                                <Menu.Item key={item.key}>
                                    {({ active }) => (
                                        <a href={item.href} target="_blank" rel="noopener" onClick={() => onDownload(item.key)}
                                            className={`block px-5 py-3.5 sm:px-4 sm:py-2.5 ${active ? 'bg-gray-50' : ''}`}>
                                            <span className="block text-sm font-semibold text-gray-800">{item.label}</span>
                                            {item.hint && <span className="block text-xs text-gray-500 mt-0.5">{item.hint}</span>}
                                        </a>
                                    )}
                                </Menu.Item>
                            ))}
                        </Menu.Items>
                    </Transition>
                </>
            )}
        </Menu>
    );
}
