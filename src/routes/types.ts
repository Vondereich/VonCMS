import type { useContent, useSettings } from '../hooks';

export type ContentActions = ReturnType<typeof useContent>;
export type UpdateSettings = ReturnType<typeof useSettings>['handleUpdateSettings'];
