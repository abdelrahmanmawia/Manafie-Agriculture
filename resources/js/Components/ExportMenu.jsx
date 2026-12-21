import { Menu, Transition } from '@headlessui/react';
import { Fragment } from 'react';

/**
 * One "Exporter ▾" button for a set of downloads, instead of a row of equal buttons.
 * items: [{ key, label, hint?, href }] — each opens in a new tab (the file downloads);
 * `busyKey` is the key being generated (the button reads "Génération…" meanwhile).
 */
export default function ExportMenu({ items, busyKey = null, onDownload = () => {}, size = 'md', align = 'right' }) {
    const visibles = items.filter(Boolean);
    if (visibles.length === 0) return null;
    const occupe = visibles.some(i => i.key === busyKey);
    const taille = size === 'sm' ? 'min-h-[40px] px-3 py-2 text-xs' : 'px-4 py-2 text-sm';

    return (
        <Menu as="div" className="relative inline-block text-left">
            <Menu.Button className={`inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white font-bold text-gray-700 hover:bg-gray-50 ${taille}`}>
                <svg className="w-4 h-4 text-green-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
                {occupe ? 'Génération…' : 'Exporter'}
                <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 9l-7 7-7-7" /></svg>
            </Menu.Button>
            <Transition as={Fragment}
                enter="transition ease-out duration-100" enterFrom="opacity-0 scale-95" enterTo="opacity-100 scale-100"
                leave="transition ease-in duration-75" leaveFrom="opacity-100 scale-100" leaveTo="opacity-0 scale-95">
                <Menu.Items className={`absolute z-30 mt-2 w-64 rounded-xl bg-white shadow-lg ring-1 ring-black/5 py-1 focus:outline-none ${align === 'left' ? 'left-0 origin-top-left' : 'right-0 origin-top-right'}`}>
                    {visibles.map(item => (
                        <Menu.Item key={item.key}>
                            {({ active }) => (
                                <a href={item.href} target="_blank" rel="noopener" onClick={() => onDownload(item.key)}
                                    className={`block px-4 py-2.5 ${active ? 'bg-gray-50' : ''}`}>
                                    <span className="block text-sm font-semibold text-gray-800">{item.label}</span>
                                    {item.hint && <span className="block text-xs text-gray-500 mt-0.5">{item.hint}</span>}
                                </a>
                            )}
                        </Menu.Item>
                    ))}
                </Menu.Items>
            </Transition>
        </Menu>
    );
}
