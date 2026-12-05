"use client";

import { Fragment, useState } from "react";
import type { TemplateComponent } from "@/types/whatsapp";

/** Renders template text with {{variables}} highlighted, or filled from values. */
function Text({ text, values }: { text: string; values?: string[] | Record<string, string> }) {
  const parts = text.split(/(\{\{\s*\w+\s*\}\})/g);
  return (
    <>
      {parts.map((p, i) => {
        const m = p.match(/^\{\{\s*(\w+)\s*\}\}$/);
        if (!m) return <Fragment key={i}>{p}</Fragment>;
        const key = m[1];
        const v = Array.isArray(values) ? values[Number(key) - 1] : values?.[key];
        return v ? (
          <span key={i} className="rounded bg-accent-soft px-0.5 text-accent">
            {v}
          </span>
        ) : (
          <span key={i} className="rounded bg-warn-soft px-0.5 font-medium text-warn">
            {p}
          </span>
        );
      })}
    </>
  );
}

const MEDIA_ICON: Record<string, string> = { IMAGE: "bi-image", VIDEO: "bi-play-btn", DOCUMENT: "bi-file-earmark-text", LOCATION: "bi-geo-alt" };

/** A message bubble in the style of a WhatsApp chat, so the admin sees roughly what the customer sees. */
export function TemplatePreview({
  components,
  values,
}: {
  components: TemplateComponent[];
  values?: { header?: string[] | Record<string, string>; body?: string[] | Record<string, string>; mediaLink?: string };
}) {
  const header = components.find((c) => c.type === "HEADER");
  const body = components.find((c) => c.type === "BODY");
  const footer = components.find((c) => c.type === "FOOTER");
  const buttons = components.find((c) => c.type === "BUTTONS")?.buttons ?? [];
  const [brokenImage, setBrokenImage] = useState(false);

  return (
    <div className="rounded-[var(--radius-panel)] bg-[#e9e4dc] p-4">
      <div className="max-w-sm rounded-lg rounded-tl-none bg-white text-[14px] leading-snug text-[#111b21] shadow-sm">
        {header ? (
          header.format && header.format !== "TEXT" ? (
            values?.mediaLink && header.format === "IMAGE" && !brokenImage ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={values.mediaLink} alt="Header" className="h-40 w-full rounded-t-lg object-cover" onError={() => setBrokenImage(true)} />
            ) : (
              <div className="m-1 grid h-32 place-items-center rounded-md bg-[#d9dde0] text-[#54656f]">
                <span className="flex items-center gap-2 text-[13px]">
                  <i className={`bi ${MEDIA_ICON[header.format] ?? "bi-paperclip"} text-lg`} aria-hidden />
                  {header.format.toLowerCase()} header
                </span>
              </div>
            )
          ) : header.text ? (
            <p className="px-3 pt-2 font-semibold">
              <Text text={header.text} values={values?.header} />
            </p>
          ) : null
        ) : null}
        {body?.text ? (
          <p className="whitespace-pre-wrap px-3 pt-2">
            <Text text={body.text} values={values?.body} />
          </p>
        ) : null}
        {footer?.text ? <p className="px-3 pt-1 text-[12px] text-[#667781]">{footer.text}</p> : null}
        <p className="px-3 pb-1.5 pt-0.5 text-right text-[11px] text-[#667781]">12:00</p>
        {buttons.length ? (
          <div className="divide-y divide-[#e9edef] border-t border-[#e9edef]">
            {buttons.map((b, i) => (
              <p key={i} className="flex items-center justify-center gap-1.5 py-2 text-[13px] font-medium text-[#027eb5]">
                <i
                  className={`bi ${b.type === "URL" ? "bi-box-arrow-up-right" : b.type === "PHONE_NUMBER" ? "bi-telephone" : b.type === "COPY_CODE" ? "bi-copy" : "bi-reply"}`}
                  aria-hidden
                />
                {b.text}
              </p>
            ))}
          </div>
        ) : null}
      </div>
    </div>
  );
}
