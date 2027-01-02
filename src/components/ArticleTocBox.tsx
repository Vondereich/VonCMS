import React, { useId, useState } from 'react';
import { ChevronDown } from 'lucide-react';
import type { ArticleTocItem } from '../utils/articleToc';

const TocLink: React.FC<{ item: ArticleTocItem }> = ({ item }) => (
  <a className="voncms-toc-link" href={`#${encodeURIComponent(item.id)}`}>
    {item.text}
  </a>
);

const ArticleTocBox: React.FC<{ items: ArticleTocItem[] }> = ({ items }) => {
  const [isOpen, setIsOpen] = useState(true);
  const baseId = useId();
  const titleId = `${baseId}-title`;
  const listId = `${baseId}-list`;

  // An H3 belongs to the H2 before it. One that comes first stands on its own.
  const groups: { item: ArticleTocItem; details: ArticleTocItem[] }[] = [];
  items.forEach((item) => {
    const group = groups.at(-1);
    if (item.level === 3 && group?.item.level === 2) group.details.push(item);
    else groups.push({ item, details: [] });
  });

  return (
    <nav className="voncms-toc not-prose" aria-labelledby={titleId} data-voncms-toc>
      <button
        type="button"
        className="voncms-toc-toggle"
        aria-expanded={isOpen}
        aria-controls={listId}
        onClick={() => setIsOpen((current) => !current)}
      >
        <span id={titleId}>Table of Contents</span>
        <ChevronDown size={18} aria-hidden="true" />
      </button>
      <ol id={listId} hidden={!isOpen}>
        {groups.map(({ item, details }) => (
          <li key={item.id}>
            <TocLink item={item} />
            {details.length > 0 && (
              <ol>
                {details.map((detail) => (
                  <li key={detail.id}>
                    <TocLink item={detail} />
                  </li>
                ))}
              </ol>
            )}
          </li>
        ))}
      </ol>
    </nav>
  );
};

export default ArticleTocBox;
