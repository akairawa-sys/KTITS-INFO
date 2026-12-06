const SNOWFLAKES = [
  { x: 3, y: 12, size: 25, duration: 19, delay: -7, drift: 54, opacity: 0.52, rotate: 12 },
  { x: 10, y: 68, size: 17, duration: 23, delay: -18, drift: -38, opacity: 0.42, rotate: 45 },
  { x: 16, y: 34, size: 31, duration: 25, delay: -11, drift: 72, opacity: 0.48, rotate: 8 },
  { x: 23, y: 84, size: 19, duration: 21, delay: -3, drift: -46, opacity: 0.50, rotate: 30 },
  { x: 30, y: 52, size: 15, duration: 18, delay: -14, drift: 34, opacity: 0.38, rotate: 60 },
  { x: 37, y: 20, size: 23, duration: 26, delay: -22, drift: -64, opacity: 0.46, rotate: 18 },
  { x: 44, y: 75, size: 29, duration: 24, delay: -9, drift: 48, opacity: 0.42, rotate: 52 },
  { x: 51, y: 43, size: 16, duration: 20, delay: -16, drift: -35, opacity: 0.48, rotate: 5 },
  { x: 58, y: 8, size: 27, duration: 27, delay: -20, drift: 62, opacity: 0.44, rotate: 38 },
  { x: 64, y: 62, size: 18, duration: 22, delay: -5, drift: -52, opacity: 0.50, rotate: 15 },
  { x: 70, y: 29, size: 33, duration: 28, delay: -24, drift: 76, opacity: 0.40, rotate: 48 },
  { x: 76, y: 89, size: 20, duration: 19, delay: -12, drift: -42, opacity: 0.48, rotate: 25 },
  { x: 82, y: 48, size: 24, duration: 24, delay: -2, drift: 56, opacity: 0.46, rotate: 65 },
  { x: 89, y: 16, size: 16, duration: 21, delay: -17, drift: -32, opacity: 0.42, rotate: 10 },
  { x: 95, y: 72, size: 28, duration: 26, delay: -8, drift: -68, opacity: 0.50, rotate: 42 },
  { x: 7, y: 93, size: 14, duration: 18, delay: -13, drift: 28, opacity: 0.40, rotate: 20 },
  { x: 48, y: 96, size: 21, duration: 23, delay: -21, drift: 44, opacity: 0.42, rotate: 55 },
  { x: 93, y: 38, size: 18, duration: 20, delay: -6, drift: -48, opacity: 0.46, rotate: 32 },
];

export function SantaHat() {
  return (
    <svg className="santa-hat" viewBox="0 0 120 100" aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id="new-year-hat-red" x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#f43f4f" />
          <stop offset="0.58" stopColor="#d7193f" />
          <stop offset="1" stopColor="#a90c32" />
        </linearGradient>
        <radialGradient id="new-year-hat-fur" cx="0.35" cy="0.25" r="0.8">
          <stop offset="0" stopColor="#ffffff" />
          <stop offset="0.7" stopColor="#f4f8ff" />
          <stop offset="1" stopColor="#cfdded" />
        </radialGradient>
      </defs>
      <path d="M28 69C34 39 51 17 78 11c18-4 31 4 34 20-17-8-30 0-34 14-3 10 2 19 14 27Z" fill="url(#new-year-hat-red)" />
      <path d="M42 59c8-22 23-35 41-41-14 10-23 24-26 43Z" fill="#ff6873" opacity="0.5" />
      <path d="M19 69c18-8 54-6 79 4 8 3 9 12 2 17-18 11-61 8-81-3-8-4-8-14 0-18Z" fill="url(#new-year-hat-fur)" stroke="#d9e5f2" strokeWidth="2" />
      <path d="M25 76c20-5 48-2 67 5" fill="none" stroke="#ffffff" strokeWidth="5" strokeLinecap="round" opacity="0.8" />
      <circle cx="105" cy="26" r="16" fill="url(#new-year-hat-fur)" stroke="#d9e5f2" strokeWidth="2" />
      <circle cx="100" cy="21" r="5" fill="#ffffff" opacity="0.9" />
    </svg>
  );
}

function Snowflake({ flake }) {
  const style = {
    '--snow-x': `${flake.x}%`,
    '--snow-rest': `${flake.y}%`,
    '--snow-size': `${flake.size}px`,
    '--snow-duration': `${flake.duration}s`,
    '--snow-delay': `${flake.delay}s`,
    '--snow-drift': `${flake.drift}px`,
    '--snow-rotate': `${flake.rotate}deg`,
    opacity: flake.opacity,
  };
  return (
    <svg className="new-year-snowflake" style={style} viewBox="0 0 24 24" focusable="false">
      <path d="M12 2v20M2 12h20M4.9 4.9l14.2 14.2M19.1 4.9 4.9 19.1M12 2 9.5 5M12 2l2.5 3M12 22l-2.5-3M12 22l2.5-3M2 12l3-2.5M2 12l3 2.5M22 12l-3-2.5M22 12l-3 2.5M4.9 4.9 8.4 5M4.9 4.9 5 8.4M19.1 19.1 15.6 19M19.1 19.1 19 15.6M19.1 4.9 19 8.4M19.1 4.9 15.6 5M4.9 19.1 5 15.6M4.9 19.1 8.4 19" />
    </svg>
  );
}

function Garland() {
  return (
    <svg className="new-year-garland" viewBox="0 0 560 150" focusable="false">
      <defs>
        <linearGradient id="new-year-pine" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stopColor="#20715c" />
          <stop offset="1" stopColor="#0c423b" />
        </linearGradient>
        <radialGradient id="new-year-ornament-red" cx="0.3" cy="0.22" r="0.85">
          <stop offset="0" stopColor="#ff8b91" />
          <stop offset="0.35" stopColor="#ed344d" />
          <stop offset="1" stopColor="#a70c32" />
        </radialGradient>
        <radialGradient id="new-year-ornament-blue" cx="0.3" cy="0.22" r="0.85">
          <stop offset="0" stopColor="#bceaff" />
          <stop offset="0.35" stopColor="#4b9fe8" />
          <stop offset="1" stopColor="#3153a6" />
        </radialGradient>
        <linearGradient id="new-year-gold" x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#fff1a3" />
          <stop offset="0.5" stopColor="#f5bd3c" />
          <stop offset="1" stopColor="#c98517" />
        </linearGradient>
      </defs>
      <path d="M8 18C90 86 190 88 280 40 370 88 470 86 552 18" fill="none" stroke="#0b3c35" strokeWidth="17" strokeLinecap="round" />
      <path d="M8 15C90 80 190 82 280 34 370 82 470 80 552 15" fill="none" stroke="url(#new-year-pine)" strokeWidth="11" strokeLinecap="round" />
      <path d="m22 28-3-18m3 18 17-7m12 25-3-20m3 20 18-8m12 30-2-22m2 22 19-10m14 21-3-22m3 22 17-12m18 18-2-22m2 22 17-12m20 13-1-22m1 22 15-15m22 7V27m0 18 13-17m23 10 2-22m-2 22 15-16m20 23 3-22m-3 22 17-14m15 26 3-22m-3 22 18-11m13 29 4-22m-4 22 19-9m10 26 5-20m-5 20 18-7" fill="none" stroke="#2d8469" strokeWidth="4" strokeLinecap="round" />
      <path d="m36 39-14 2m46 18-17 5m50 9-17 8m51-1-13 12m48-14-10 15m46-23-7 17m44-22-3 18m44-15 3 18m42-8 7 17m40-28 10 16m38-37 13 12m33-42 15 9" fill="none" stroke="#6aa77f" strokeWidth="3" strokeLinecap="round" opacity="0.75" />
      <g className="new-year-light" style={{ '--light-delay': '-0.4s' }}>
        <circle cx="52" cy="43" r="7" fill="#ffd65a" />
        <circle cx="50" cy="41" r="2.5" fill="#ffffff" />
      </g>
      <g className="new-year-light" style={{ '--light-delay': '-1.8s' }}>
        <circle cx="154" cy="69" r="7" fill="#ff6b72" />
        <circle cx="152" cy="67" r="2.5" fill="#ffffff" />
      </g>
      <g className="new-year-light" style={{ '--light-delay': '-2.7s' }}>
        <circle cx="239" cy="56" r="7" fill="#8bd7ff" />
        <circle cx="237" cy="54" r="2.5" fill="#ffffff" />
      </g>
      <g className="new-year-light" style={{ '--light-delay': '-1.1s' }}>
        <circle cx="321" cy="56" r="7" fill="#ffd65a" />
        <circle cx="319" cy="54" r="2.5" fill="#ffffff" />
      </g>
      <g className="new-year-light" style={{ '--light-delay': '-2.2s' }}>
        <circle cx="406" cy="69" r="7" fill="#ff6b72" />
        <circle cx="404" cy="67" r="2.5" fill="#ffffff" />
      </g>
      <g className="new-year-light" style={{ '--light-delay': '-0.8s' }}>
        <circle cx="508" cy="43" r="7" fill="#8bd7ff" />
        <circle cx="506" cy="41" r="2.5" fill="#ffffff" />
      </g>
      <g transform="translate(112 61)">
        <path d="M0 0v18" stroke="#b28a35" strokeWidth="2" />
        <g className="new-year-ornament" style={{ '--ornament-delay': '-1.2s' }}>
          <rect x="-6" y="16" width="12" height="7" rx="2" fill="url(#new-year-gold)" />
          <circle cx="0" cy="39" r="18" fill="url(#new-year-ornament-red)" />
          <path d="M-12 36c8 5 16 5 24 0M-11 44c7 4 15 4 22 0" fill="none" stroke="#ffd66b" strokeWidth="2.5" opacity="0.9" />
          <ellipse cx="-6" cy="31" rx="4" ry="6" fill="#ffffff" opacity="0.55" />
        </g>
      </g>
      <g transform="translate(280 38)">
        <path d="M0 0v26" stroke="#b28a35" strokeWidth="2" />
        <g className="new-year-ornament" style={{ '--ornament-delay': '-2.6s' }}>
          <rect x="-6" y="23" width="12" height="7" rx="2" fill="url(#new-year-gold)" />
          <path d="M0 29C17 42 21 51 16 61 12 70 4 75 0 82-4 75-12 70-16 61-21 51-17 42 0 29Z" fill="url(#new-year-gold)" />
          <path d="m0 43 3 7 8 1-6 5 2 8-7-4-7 4 2-8-6-5 8-1Z" fill="#fff5c4" opacity="0.85" />
        </g>
      </g>
      <g transform="translate(448 61)">
        <path d="M0 0v18" stroke="#b28a35" strokeWidth="2" />
        <g className="new-year-ornament" style={{ '--ornament-delay': '-0.5s' }}>
          <rect x="-6" y="16" width="12" height="7" rx="2" fill="url(#new-year-gold)" />
          <circle cx="0" cy="39" r="18" fill="url(#new-year-ornament-blue)" />
          <path d="M0 25v28M-14 39h28M-10 29l20 20M10 29l-20 20" fill="none" stroke="#e9f8ff" strokeWidth="2" opacity="0.85" />
          <ellipse cx="-6" cy="31" rx="4" ry="6" fill="#ffffff" opacity="0.5" />
        </g>
      </g>
    </svg>
  );
}

function Stocking({ side }) {
  return (
    <svg className={`new-year-stocking new-year-stocking--${side}`} viewBox="0 0 90 120" focusable="false">
      <path d="M25 17C15 2 4 9 11 21" fill="none" stroke="#d6a536" strokeWidth="5" strokeLinecap="round" />
      <path d="M25 29h40v40c0 12 12 14 17 21 8 13-4 25-20 25H36c-18 0-27-13-20-27 5-9 9-14 9-25Z" fill="#c91f42" stroke="#9f1737" strokeWidth="2" />
      <path d="M18 82c7 4 15 9 20 19 3 6 3 10 1 14-17 1-29-9-24-23 1-4 2-7 3-10ZM61 80c2 7 14 11 19 18 5 8 0 15-8 17-6-13-15-17-24-20Z" fill="#176653" />
      <path d="M21 8h47c6 0 10 5 9 11l-2 13c-1 6-6 9-12 8-14-4-28-4-42 0-6 1-11-3-11-9l1-14c0-5 4-9 10-9Z" fill="#f7fbff" stroke="#d6e4ef" strokeWidth="2" />
      <path d="M19 15c15-4 34-3 50 1" fill="none" stroke="#ffffff" strokeWidth="6" strokeLinecap="round" />
      <path d="M45 49v22M34 60h22M37 52l16 16M53 52 37 68" fill="none" stroke="#ffd873" strokeWidth="3" strokeLinecap="round" />
      <circle cx="45" cy="60" r="3" fill="#fff4bc" />
    </svg>
  );
}

function Snowman({ side }) {
  const gradientId = `new-year-snowman-${side}`;
  return (
    <svg className="new-year-snowman" viewBox="0 0 150 190" focusable="false">
      <defs>
        <radialGradient id={gradientId} cx="0.32" cy="0.22" r="0.9">
          <stop offset="0" stopColor="#ffffff" />
          <stop offset="0.65" stopColor="#f4f9ff" />
          <stop offset="1" stopColor="#c8dcec" />
        </radialGradient>
      </defs>
      <ellipse cx="76" cy="179" rx="57" ry="8" fill="#8cb9d5" opacity="0.22" />
      <path d="M44 105 15 88m110 20 17-23M19 89l-7-10m7 10-11 1m130 4 9-8m-9 8 10 3" fill="none" stroke="#80634d" strokeWidth="5" strokeLinecap="round" />
      <circle cx="75" cy="140" r="41" fill={`url(#${gradientId})`} stroke="#bfd4e5" strokeWidth="2" />
      <circle cx="75" cy="94" r="32" fill={`url(#${gradientId})`} stroke="#bfd4e5" strokeWidth="2" />
      <circle cx="75" cy="52" r="26" fill={`url(#${gradientId})`} stroke="#bfd4e5" strokeWidth="2" />
      <path className="new-year-snowman__scarf" d="M48 73c17 8 37 8 54 0l3 13c-19 10-41 10-60 0Z" fill="#d52645" />
      <path className="new-year-snowman__scarf" d="M91 82c7 15 8 30 4 46l15 4c6-20 4-37-4-53Z" fill="#b5173a" />
      <path d="m97 91 12-3m-10 12 12-3m-11 12 12-3m-11 12 11-3" stroke="#f17885" strokeWidth="2" />
      <path d="M50 30h50V12c0-7-5-10-11-10H61c-7 0-11 4-11 11Z" fill="#254b67" />
      <path d="M50 22h50v10H50Z" fill="#e3ad3c" />
      <path d="M42 29h66c5 0 6 8 1 10-19 5-48 5-67 0-5-2-5-10 0-10Z" fill="#183b55" />
      <circle cx="65" cy="48" r="3.3" fill="#243b4c" />
      <circle cx="84" cy="48" r="3.3" fill="#243b4c" />
      <circle cx="57" cy="59" r="5" fill="#ef9a9a" opacity="0.35" />
      <circle cx="92" cy="59" r="5" fill="#ef9a9a" opacity="0.35" />
      <path d="m74 54 24 7-24 4Z" fill="#ed8b32" />
      <path d="M62 66c7 7 18 7 25 0" fill="none" stroke="#3f5260" strokeWidth="2.5" strokeLinecap="round" strokeDasharray="1 5" />
      <circle cx="75" cy="102" r="4" fill="#29495c" />
      <circle cx="75" cy="124" r="4" fill="#29495c" />
      <circle cx="75" cy="148" r="4" fill="#29495c" />
      <path d="M52 131c8 19 26 29 46 25" fill="none" stroke="#ffffff" strokeWidth="5" strokeLinecap="round" opacity="0.65" />
    </svg>
  );
}

export function NewYearDecor({ enabled }) {
  if (!enabled) return null;
  return (
    <div className="new-year-decor" aria-hidden="true">
      <div className="new-year-snow">
        {SNOWFLAKES.map((flake, index) => <Snowflake key={index} flake={flake} />)}
      </div>
      <Garland />
      <div className="new-year-corner new-year-corner--left">
        <Stocking side="left" />
        <Snowman side="left" />
      </div>
      <div className="new-year-corner new-year-corner--right">
        <Snowman side="right" />
        <Stocking side="right" />
      </div>
    </div>
  );
}
