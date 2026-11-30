import React from 'react';
import LegacyGravatar from 'react-gravatar';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, utf8ToBytes } from '@noble/hashes/utils.js';

type GravatarProps = Pick<
  React.ComponentProps<typeof LegacyGravatar>,
  'email' | 'md5' | 'size' | 'rating' | 'default' | 'className' | 'style'
> & { alt?: string };

/** Shared lookup only; custom avatar URLs still belong to SafeImage. */
const Gravatar: React.FC<GravatarProps> = ({
  email,
  md5,
  size,
  rating,
  default: defaultImage,
  className,
  style,
  alt = 'User avatar',
}) => {
  // Existing comment hashes cannot be upgraded without recovering a private email.
  const storedHash = typeof md5 === 'string' ? md5.trim().toLowerCase() : '';
  const hash = /^(?:[a-f0-9]{32}|[a-f0-9]{64})$/.test(storedHash)
    ? storedHash
    : bytesToHex(
        sha256(utf8ToBytes((typeof email === 'string' ? email : '').trim().toLowerCase()))
      );

  return (
    <LegacyGravatar
      md5={hash}
      size={size}
      rating={rating}
      default={defaultImage}
      className={className}
      style={style}
      alt={alt}
      protocol="https://"
    />
  );
};

export default Gravatar;
