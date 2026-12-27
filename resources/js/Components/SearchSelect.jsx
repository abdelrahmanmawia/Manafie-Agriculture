import { useEffect, useRef, useState } from 'react';

// "Fatima Bounani" is found by "fat bou", "BOUNANI" or "fatima bounâni": case, accents and
// the order of the words don't matter.
const normaliser = (texte) => String(texte ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/**
 * A list to pick from that can be searched by typing — in place of a <select>, whose typing
 * jumps from name to name without showing what was typed. The field shows what is typed and the
 * list keeps the options that contain every word of it; click one, or arrows + Enter. Leaving
 * the field keeps the value it had.
 *
 * options: [{ value, label, hint?, disabled? }] — hint is a grey second piece (a stock, a plate).
 * emptyLabel: when set, a first option of that text clears the value (an optional field).
 */
export default function SearchSelect({
    id,
    value,
    onChange,
    options,
    placeholder = '-- Sélectionner --',
    emptyLabel = null,
    className = '',
    wrapperClassName = '',
    disabled = false,
    required = false,
    ...rest
}) {
    const selected = options.find((o) => String(o.value) === String(value ?? ''));
    const [term, setTerm] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const liste = useRef(null);

    const mots = normaliser(term).split(/\s+/).filter(Boolean);
    const trouvees = options.filter((o) => {
        if (!mots.length) return true;
        const texte = normaliser(`${o.label} ${o.hint ?? ''}`);
        return mots.every((m) => texte.includes(m));
    });
    const choix = [
        ...(emptyLabel !== null && !mots.length ? [{ value: '', label: emptyLabel, vide: true }] : []),
        ...trouvees,
    ];

    // The highlighted line stays in view while moving with the arrows.
    useEffect(() => {
        if (!open || !liste.current) return;
        liste.current.querySelector(`[data-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [active, open]);

    const premierChoisissable = (depuis, pas) => {
        for (let i = depuis; i >= 0 && i < choix.length; i += pas) if (!choix[i].disabled) return i;
        return -1;
    };

    const choisir = (option) => {
        if (!option || option.disabled) return;
        onChange(String(option.value));
        setTerm('');
        setOpen(false);
    };

    const ouvrir = () => {
        setOpen(true);
        setTerm('');
        const i = choix.findIndex((o) => String(o.value) === String(value ?? ''));
        setActive(i >= 0 ? i : 0);
    };

    const onKeyDown = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (!open) return ouvrir();
            const i = premierChoisissable(active + 1, 1);
            if (i >= 0) setActive(i);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            const i = premierChoisissable(active - 1, -1);
            if (i >= 0) setActive(i);
        } else if (e.key === 'Enter' && open) {
            e.preventDefault(); // choose, don't submit the form
            choisir(choix[active]);
        } else if (e.key === 'Escape' && open) {
            e.stopPropagation(); // close the list, not the dialog around it
            setOpen(false);
            setTerm('');
        }
    };

    const texteChoisi = selected ? `${selected.label}${selected.hint ? ` — ${selected.hint}` : ''}` : '';

    return (
        <div className={`relative ${wrapperClassName}`}>
            <input
                {...rest}
                id={id}
                type="text"
                role="combobox"
                aria-expanded={open}
                autoComplete="off"
                disabled={disabled}
                className={`${className} pr-8 ${disabled ? 'bg-gray-100 text-gray-400' : ''}`}
                value={open ? term : texteChoisi}
                placeholder={open ? (texteChoisi || 'Tapez pour chercher…') : placeholder}
                onFocus={ouvrir}
                onClick={() => { if (!open) ouvrir(); }}
                onBlur={() => { setOpen(false); setTerm(''); }}
                onChange={(e) => {
                    setTerm(e.target.value);
                    setOpen(true);
                    const reste = e.target.value.trim();
                    setActive(reste || emptyLabel === null ? 0 : 1);
                }}
                onKeyDown={onKeyDown}
            />
            {/* The field must be filled: a hidden copy the browser checks before sending. */}
            {required && (
                <input tabIndex={-1} aria-hidden="true" required value={value ?? ''} onChange={() => {}}
                    className="absolute bottom-0 left-1/2 h-px w-px opacity-0 pointer-events-none" />
            )}
            <svg className="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 mt-0.5 h-4 w-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                {open
                    ? <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z" />
                    : <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4" />}
            </svg>
            {open && (
                <div ref={liste} role="listbox" className="absolute z-50 w-full mt-1 bg-white border border-gray-200 rounded-xl shadow-lg max-h-60 overflow-y-auto">
                    {choix.map((option, i) => (
                        <button
                            key={option.vide ? '__vide' : option.value}
                            type="button"
                            role="option"
                            aria-selected={String(option.value) === String(value ?? '') && !option.vide}
                            data-index={i}
                            disabled={option.disabled}
                            // mousedown would blur the field first and close the list before the click
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => choisir(option)}
                            onMouseEnter={() => !option.disabled && setActive(i)}
                            className={`w-full text-left px-3 py-2.5 text-sm transition-colors flex items-baseline justify-between gap-3
                                ${option.disabled ? 'text-gray-300 cursor-not-allowed' : i === active ? 'bg-primary-50 text-primary-800' : 'text-gray-800'}
                                ${option.vide ? 'text-gray-500 italic border-b border-gray-100' : ''}
                                ${String(option.value) === String(value ?? '') && !option.vide ? 'font-bold' : ''}`}
                        >
                            <span className="min-w-0">{option.label}</span>
                            {option.hint && <span className={`shrink-0 text-xs ${option.disabled ? 'text-gray-300' : 'text-gray-400'}`}>{option.hint}</span>}
                        </button>
                    ))}
                    {trouvees.length === 0 && <p className="px-3 py-3 text-xs font-bold text-gray-400">Rien ne correspond à « {term} »</p>}
                </div>
            )}
        </div>
    );
}
