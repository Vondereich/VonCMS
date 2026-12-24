import React from 'react';
import Gravatar from '../../../components/Gravatar';
import { SafeImage } from '../../../components/SafeImage';

// ===== AVATAR COMPONENT =====
const DigestAvatar: React.FC<{
  url?: string;
  name: string;
  email?: string;
  size?: string;
  className?: string;
}> = ({ url, name, email, size = 'w-8 h-8', className = '' }) => (
  <div
    className={`${size} rounded-full overflow-hidden ${className} shrink-0 ring-2 ring-white/10`}
  >
    <SafeImage
      src={url}
      alt={name}
      className="w-full h-full object-cover"
      fallback={
        <Gravatar
          email={email || name}
          alt={name}
          size={100}
          className="w-full h-full object-cover"
          default="identicon"
        />
      }
    />
  </div>
);

export default DigestAvatar;
