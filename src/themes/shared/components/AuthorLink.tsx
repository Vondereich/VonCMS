import React from 'react';
import type { Post } from '../../../types';

type AuthorLinkProps = React.AnchorHTMLAttributes<HTMLAnchorElement> & {
  author: Pick<Post, 'author_data'>;
};

const AuthorLink: React.FC<AuthorLinkProps> = ({ author, children, ...props }) => {
  if (author.author_data?.hasProfile !== false) {
    return <a {...props}>{children}</a>;
  }

  const className = props.className
    ?.split(/\s+/)
    .filter((value) => value !== 'cursor-pointer' && !/^(?:dark:)?hover:/.test(value))
    .join(' ');
  return (
    <span className={className} style={{ ...props.style, cursor: 'default' }}>
      {children}
    </span>
  );
};

export default AuthorLink;
