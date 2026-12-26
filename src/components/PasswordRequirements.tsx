import { AlertCircle, Check } from 'lucide-react';
import { PASSWORD_REQUIREMENTS } from '../utils/passwordRequirements';

const TONES = {
  // Follows the site's light or dark mode.
  auto: {
    met: 'text-emerald-700 dark:text-emerald-400',
    missing: 'text-red-600 dark:text-red-400',
  },
  // For forms whose background never changes with that mode.
  light: { met: 'text-emerald-700', missing: 'text-red-600' },
  dark: { met: 'text-emerald-400', missing: 'text-red-400' },
};

interface PasswordRequirementsProps {
  password: string;
  tone?: keyof typeof TONES;
}

/** Live checklist under a new-password field. Nothing shows until typing starts. */
export default function PasswordRequirements({
  password,
  tone = 'auto',
}: PasswordRequirementsProps) {
  if (!password) return null;
  return (
    <ul data-password-requirements="" className="mt-2 list-none space-y-1 p-0">
      {PASSWORD_REQUIREMENTS.map(({ label, isMet }) => {
        const met = isMet(password);
        const Icon = met ? Check : AlertCircle;
        return (
          <li
            key={label}
            data-met={met}
            className={`flex items-center gap-2 text-xs ${TONES[tone][met ? 'met' : 'missing']}`}
          >
            <Icon size={12} aria-hidden="true" className="shrink-0" />
            <span data-rule="">{label}</span>
            <span className="sr-only">{met ? '(done)' : '(missing)'}</span>
          </li>
        );
      })}
    </ul>
  );
}
