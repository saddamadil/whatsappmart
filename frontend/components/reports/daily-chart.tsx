"use client";

import { CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { formatNumber } from "@/lib/utils";

const SERIES = [
  { key: "sent", label: "Sent", color: "#8a96a8" },
  { key: "delivered", label: "Delivered", color: "#0b6e4f" },
  { key: "read", label: "Read", color: "#2457a6" },
  { key: "replies", label: "Replies", color: "#9a5a06" },
  { key: "failed", label: "Failed", color: "#b42318" },
] as const;

/** Daily campaign activity. Colors follow the app tokens; series are labelled in the legend and tooltip. */
export function DailyChart({ data }: { data: { day: string; sent: number; delivered: number; read: number; failed: number; replies: number }[] }) {
  const fmt = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: "numeric", month: "short" });
  return (
    <div className="h-64 w-full" role="img" aria-label="Messages per day: sent, delivered, read, replies and failed">
      <ResponsiveContainer width="100%" height="100%">
        <LineChart data={data} margin={{ top: 8, right: 12, bottom: 0, left: -8 }}>
          <CartesianGrid stroke="#e4e8ef" vertical={false} />
          <XAxis dataKey="day" tickFormatter={fmt} tick={{ fontSize: 11, fill: "#5d6b82" }} tickLine={false} axisLine={{ stroke: "#cfd6e1" }} minTickGap={24} />
          <YAxis tick={{ fontSize: 11, fill: "#5d6b82" }} tickLine={false} axisLine={false} allowDecimals={false} tickFormatter={(v) => formatNumber(v)} width={48} />
          <Tooltip
            labelFormatter={(d) => fmt(String(d))}
            formatter={(v, name) => [formatNumber(Number(v)), String(name)]}
            contentStyle={{ borderRadius: 8, borderColor: "#e4e8ef", fontSize: 12 }}
          />
          <Legend iconType="plainline" wrapperStyle={{ fontSize: 12, paddingTop: 4 }} />
          {SERIES.map((s) => (
            <Line key={s.key} type="monotone" dataKey={s.key} name={s.label} stroke={s.color} strokeWidth={s.key === "sent" ? 1.5 : 2} dot={false} isAnimationActive={false} />
          ))}
        </LineChart>
      </ResponsiveContainer>
    </div>
  );
}
