import { hasPasswordSpecialCharacter } from './security';

export const NEW_PASSWORD_PLACEHOLDER = '8+ chars, A-Z, 0-9, !@#';

/** The same rules PHP applies when a password is saved. */
export const PASSWORD_REQUIREMENTS: { label: string; isMet: (password: string) => boolean }[] = [
  { label: 'Minimum 8 characters', isMet: (password) => password.length >= 8 },
  { label: 'At least 1 uppercase letter', isMet: (password) => /[A-Z]/.test(password) },
  { label: 'At least 1 number', isMet: (password) => /[0-9]/.test(password) },
  { label: 'At least 1 special character', isMet: hasPasswordSpecialCharacter },
];

/** Says what a new password still needs, or null when every rule is met. */
export const getPasswordProblem = (password: string): string | null => {
  const missing = PASSWORD_REQUIREMENTS.filter(({ isMet }) => !isMet(password)).map(
    ({ label }) => label[0].toLowerCase() + label.slice(1)
  );
  return missing.length > 0 ? `Password still needs: ${missing.join(', ')}.` : null;
};
