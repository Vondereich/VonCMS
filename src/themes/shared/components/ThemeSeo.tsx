import React from 'react';
import VonSEO from '../../../plugins/von-core/features/seo/VonSEO';
import { isSystemPluginActive } from '../../../utils/pluginRuntime';

type ThemeSeoProps = React.ComponentProps<typeof VonSEO> & { isRoutePending?: boolean };

/** VonSEO for a theme: idle while the plugin is off or the next route is still loading. */
const ThemeSeo: React.FC<ThemeSeoProps> = ({ isRoutePending = false, ...seo }) =>
  !isRoutePending && isSystemPluginActive(seo.settings, 'vp_von_seo') ? <VonSEO {...seo} /> : null;

export default ThemeSeo;
