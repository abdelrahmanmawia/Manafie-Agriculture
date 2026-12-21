import GuestLayout from '@/Layouts/GuestLayout';
import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Head, useForm } from '@inertiajs/react';
import { t } from '@/Helpers/i18n';

export default function ForgotPassword({ status, emailDisponible = true }) {
    const { data, setData, post, processing, errors } = useForm({
        email: '',
    });

    const submit = (e) => {
        e.preventDefault();

        post(route('password.email'));
    };

    return (
        <GuestLayout>
            <Head title={t('forgot_password')} />

            {emailDisponible ? (
                <div className="mb-4 text-sm text-gray-600">
                    {t('forgot_password_msg')}
                </div>
            ) : (
                <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                    La réinitialisation par e-mail n'est pas disponible. Demandez à l'administrateur de
                    réinitialiser votre mot de passe depuis la page Utilisateurs.
                </div>
            )}

            {status && <div className="mb-4 font-medium text-sm text-green-600">{status}</div>}

            {emailDisponible && <form onSubmit={submit}>
                <TextInput
                    id="email"
                    type="email"
                    name="email"
                    value={data.email}
                    className="mt-1 block w-full"
                    isFocused={true}
                    onChange={(e) => setData('email', e.target.value)}
                />

                <InputError message={errors.email} className="mt-2" />

                <div className="flex items-center justify-end mt-4">
                    <PrimaryButton className="ms-4" disabled={processing}>
                        {t('email_password_reset_link')}
                    </PrimaryButton>
                </div>
            </form>}
        </GuestLayout>
    );
}
