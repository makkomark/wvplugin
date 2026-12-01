/* My books: downloads the member owns, books free with their plan ("Get it free", no checkout), and books on higher plans. */
import { useState } from "@wordpress/element";
import type { ReactNode } from "react";
import type { LibraryBook } from "../../../../shared/types";
import { api, errorMessage } from "../../../lib/api";
import { config } from "../../../lib/config";
import { useAsync } from "../../../hooks/useAsync";
import { Card, Chip } from "../../../components/Card";
import { Button } from "../../../components/Button";
import {
  EmptyState,
  ErrorState,
  SkeletonCard,
} from "../../../components/Feedback";
import { Icon } from "../../../components/Icon";
import { useToast } from "../../../components/Toast";

export function BooksTab() {
  const list = useAsync<LibraryBook[]>(
    async () => (await api.get<LibraryBook[]>("me/books")).data,
    [],
  );
  const books = list.data || [];
  const owned = books.filter((b) => b.state === "owned");
  const available = books.filter((b) => b.state === "available");
  const locked = books.filter((b) => b.state === "locked");
  const replace = (next: LibraryBook) =>
    list.setData((prev) =>
      (prev || []).map((b) => (b.id === next.id ? next : b)),
    );

  return (
    <div className="wvm-page">
      <div className="wvm-page__head">
        <div>
          <h1 className="wvm-h1">My books</h1>
          <p className="wvm-muted">
            Books and guides that come free with your membership. Download them
            any time.
          </p>
        </div>
      </div>

      {list.error && !list.data && (
        <ErrorState message={list.error} onRetry={list.reload} />
      )}
      {list.loading && !list.data && (
        <div className="wvm-books">
          <SkeletonCard lines={3} />
          <SkeletonCard lines={3} />
        </div>
      )}
      {list.data && books.length === 0 && (
        <Card pad="lg">
          <EmptyState icon="book" title="No books yet">
            New books for members will appear here.
          </EmptyState>
        </Card>
      )}

      {available.length > 0 && (
        <Section
          title="Free with your membership"
          note="One click and it's yours. No checkout."
        >
          {available.map((b) => (
            <BookCard key={b.id} book={b} onChange={replace} />
          ))}
        </Section>
      )}
      {owned.length > 0 && (
        <Section title="Your library">
          {owned.map((b) => (
            <BookCard key={b.id} book={b} onChange={replace} />
          ))}
        </Section>
      )}
      {locked.length > 0 && (
        <Section
          title="With a higher plan"
          note="Upgrade to get these free too."
        >
          {locked.map((b) => (
            <BookCard key={b.id} book={b} onChange={replace} />
          ))}
        </Section>
      )}
    </div>
  );
}

function Section({
  title,
  note,
  children,
}: {
  title: string;
  note?: string;
  children: ReactNode;
}) {
  return (
    <section className="wvm-books__section">
      <div className="wvm-books__head">
        <h2 className="wvm-h2">{title}</h2>
        {note && <p className="wvm-muted">{note}</p>}
      </div>
      <div className="wvm-books">{children}</div>
    </section>
  );
}

function BookCard({
  book: b,
  onChange,
}: {
  book: LibraryBook;
  onChange: (b: LibraryBook) => void;
}) {
  const toast = useToast();
  const [busy, setBusy] = useState(false);

  const claim = async () => {
    setBusy(true);
    try {
      const res = await api.post<LibraryBook>(`me/books/${b.id}/claim`);
      onChange(res.data);
      toast.success("Added to your library. We emailed you the link too.");
    } catch (e) {
      toast.error(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card className={`wvm-book is-${b.state}`} pad="none" as="article">
      <div className="wvm-book__cover">
        {b.image ? (
          <img src={b.image} alt="" loading="lazy" />
        ) : (
          <Icon name="book" size={36} />
        )}
      </div>
      <div className="wvm-book__body">
        <div className="wvm-book__chips">
          {b.state === "owned" && (
            <Chip tone="success" icon="check">
              In your library
            </Chip>
          )}
          {b.state === "available" && (
            <Chip tone="primary" icon="gift">
              Free for you
            </Chip>
          )}
          {b.state === "locked" && b.level_label && (
            <Chip tone="warning" icon="lock">
              {b.level_label}
            </Chip>
          )}
        </div>
        <h3 className="wvm-book__title">{b.name}</h3>
        {b.excerpt && <p className="wvm-book__excerpt">{b.excerpt}</p>}
        <div className="wvm-book__actions">
          {b.state === "owned" &&
            b.downloads.map((d, i) => (
              <Button
                key={d.url}
                href={d.url}
                icon="download"
                size="sm"
                variant={i === 0 ? "primary" : "secondary"}
              >
                {b.downloads.length > 1 && d.name ? d.name : "Download"}
              </Button>
            ))}
          {b.state === "available" && (
            <Button onClick={claim} loading={busy} icon="gift" size="sm">
              Get it free
            </Button>
          )}
          {b.state === "locked" && (
            <Button
              href={config.pricingUrl}
              variant="secondary"
              size="sm"
              iconRight="arrow-right"
            >
              Upgrade to get it
            </Button>
          )}
          {b.url && (
            <Button href={b.url} variant="ghost" size="sm">
              Details
            </Button>
          )}
        </div>
        {b.state === "owned" &&
          b.downloads.some((d) => d.remaining !== null || d.expires) && (
            <p className="wvm-book__meta">
              {b.downloads[0].remaining !== null &&
                `${b.downloads[0].remaining} downloads left`}
              {b.downloads[0].remaining !== null &&
                b.downloads[0].expires &&
                " · "}
              {b.downloads[0].expires &&
                `Available until ${new Date(
                  b.downloads[0].expires,
                ).toLocaleDateString()}`}
            </p>
          )}
      </div>
    </Card>
  );
}
