import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';

// A phytosanitary product's active ingredient and DAR (days before the treated zone can be
// harvested): only for a category marked phyto. The DAR fills in each treatment order's line.
export default function PhytoFields({ idPrefix, category, form }) {
    if (!category?.is_phyto) return null;

    return (
        <div className="bg-red-50/60 rounded-xl p-4">
            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <InputLabel htmlFor={`${idPrefix}_matiere_active`} value="Matière active" />
                    <TextInput
                        id={`${idPrefix}_matiere_active`}
                        className="mt-1 block w-full"
                        value={form.data.matiere_active ?? ''}
                        onChange={(e) => form.setData('matiere_active', e.target.value)}
                        placeholder="Ex : Glyphosate 360 g/L"
                    />
                    <InputError message={form.errors.matiere_active} className="mt-2" />
                </div>
                <div>
                    <InputLabel htmlFor={`${idPrefix}_dar_jours`} value="DAR (jours avant récolte)" />
                    <TextInput
                        id={`${idPrefix}_dar_jours`}
                        type="number" inputMode="numeric"
                        min="0"
                        max="365"
                        className="mt-1 block w-full"
                        value={form.data.dar_jours ?? ''}
                        onChange={(e) => form.setData('dar_jours', e.target.value)}
                        placeholder="Ex : 14"
                    />
                    <InputError message={form.errors.dar_jours} className="mt-2" />
                </div>
            </div>
        </div>
    );
}
