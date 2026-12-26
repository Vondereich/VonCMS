import React from 'react';
import Gravatar from '../../../components/Gravatar';
import { SafeImage } from '../../../components/SafeImage';

// Utility to render User Avatar
const UserAvatar: React.FC<{
  url?: string;
  name: string;
  email?: string;
  size?: string;
  className?: string;
  onClick?: (e: React.MouseEvent) => void;
}> = ({ url, name, email, size = 'w-10 h-10', className = '', onClick }) => {
  return (
    <div
      onClick={onClick}
      className={`${size} rounded-full overflow-hidden border border-neutral-200 dark:border-neutral-700 bg-neutral-100 shrink-0 ${className} ${onClick ? 'cursor-pointer hover:opacity-80 transition-opacity' : ''}`}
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
};

export default UserAvatar;
