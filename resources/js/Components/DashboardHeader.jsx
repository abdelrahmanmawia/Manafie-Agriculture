// Shared header for the three dashboard pages (SuperDashboard doesn't use this — it's a farm
// picker, not a stats dashboard). Settles the typography drift between FarmDashboard's
// `font-semibold ... tracking-widest` and Admin/Dashboard's `font-black ... tracking-tighter` on
// one standard, and gives every dashboard the same optional right-side action-button slot.
export default function DashboardHeader({ title, actions }) {
    return (
        <div className="flex flex-wrap justify-between items-center gap-x-4 gap-y-1 w-full">
            <h2 className="font-bold text-2xl text-gray-900 tracking-tight leading-tight">{title}</h2>
            {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </div>
    );
}
