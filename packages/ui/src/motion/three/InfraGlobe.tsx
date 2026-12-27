"use client";
import * as React from "react";
import { Canvas, useFrame, type ThreeEvent } from "@react-three/fiber";
import * as THREE from "three";

/* Interactive infrastructure globe: data-center markers at real coordinates, drag to rotate,
   click a marker to select it. Selection is controlled from outside so an accessible HTML list
   can drive the same state. Decorative to assistive tech (the list carries the information). */

export interface GlobeMarker { code: string; lat: number; lon: number; live: boolean; label: string }

const R = 1.6;
const toVec = (lat: number, lon: number, r = R) => {
  const phi = ((90 - lat) * Math.PI) / 180;
  const theta = ((lon + 180) * Math.PI) / 180;
  return new THREE.Vector3(-r * Math.sin(phi) * Math.cos(theta), r * Math.cos(phi), r * Math.sin(phi) * Math.sin(theta));
};

function token(name: string, fallback: string) {
  if (typeof window === "undefined") return fallback;
  return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
}

function fibonacci(n: number) {
  const pts: THREE.Vector3[] = [];
  const g = Math.PI * (3 - Math.sqrt(5));
  for (let i = 0; i < n; i++) {
    const y = 1 - (i / (n - 1)) * 2, rad = Math.sqrt(1 - y * y), t = g * i;
    pts.push(new THREE.Vector3(Math.cos(t) * rad * R, y * R, Math.sin(t) * rad * R));
  }
  return pts;
}

function Scene({ markers, selected, onSelect, paused, colors }: { markers: GlobeMarker[]; selected?: string; onSelect?: (code: string) => void; paused: boolean; colors: Record<string, string> }) {
  const group = React.useRef<THREE.Group>(null);
  const drag = React.useRef<{ x: number; y: number; vx: number; vy: number; active: boolean }>({ x: 0, y: 0, vx: 0, vy: 0, active: false });
  const target = React.useRef<{ x: number; y: number } | null>(null);
  const [hover, setHover] = React.useState<string | null>(null);

  const dotGeo = React.useMemo(() => new THREE.BufferGeometry().setFromPoints(fibonacci(900)), []);
  const positions = React.useMemo(() => markers.map((m) => ({ ...m, v: toVec(m.lat, m.lon, R * 1.01) })), [markers]);
  const arcs = React.useMemo(() => {
    const live = positions.filter((p) => p.live);
    const hub = live[0];
    if (!hub) return [];
    return live.slice(1).map((p) => {
      const mid = hub.v.clone().add(p.v).multiplyScalar(0.5).normalize().multiplyScalar(R * 1.32);
      const line = new THREE.Line(new THREE.BufferGeometry().setFromPoints(new THREE.QuadraticBezierCurve3(hub.v, mid, p.v).getPoints(40)), new THREE.LineBasicMaterial({ transparent: true, opacity: 0.6 }));
      return line;
    });
  }, [positions]);
  React.useEffect(() => { arcs.forEach((l) => (l.material as THREE.LineBasicMaterial).color.set(colors.arc!)); }, [arcs, colors.arc]);
  React.useEffect(() => () => { dotGeo.dispose(); arcs.forEach((l) => { l.geometry.dispose(); (l.material as THREE.Material).dispose(); }); }, [dotGeo, arcs]);

  // Open facing the centre of the live locations, so markers are in view from the start.
  const didInit = React.useRef(false);
  React.useEffect(() => {
    const g = group.current;
    const live = markers.filter((m) => m.live);
    if (didInit.current || !g || !live.length) return;
    didInit.current = true;
    const c = live.reduce((a, m) => a.add(toVec(m.lat, m.lon)), new THREE.Vector3()).normalize();
    const lat = (Math.asin(c.y) * 180) / Math.PI;
    g.rotation.y = -Math.atan2(c.x, c.z);
    g.rotation.x = Math.max(-0.6, Math.min(0.6, (lat * Math.PI) / 180 * 0.6));
  }, [markers]);

  // Rotate so the selected location faces the camera.
  React.useEffect(() => {
    const m = markers.find((x) => x.code === selected);
    if (!m) return;
    const v = toVec(m.lat, m.lon);
    target.current = { y: -Math.atan2(v.x, v.z), x: Math.max(-0.6, Math.min(0.6, (m.lat * Math.PI) / 180 * 0.6)) };
  }, [selected, markers]);

  useFrame((_, dt) => {
    const g = group.current;
    if (!g) return;
    if (target.current) {
      const t = target.current;
      let dy = t.y - g.rotation.y;
      dy = Math.atan2(Math.sin(dy), Math.cos(dy));
      g.rotation.y += dy * Math.min(1, dt * 4);
      g.rotation.x += (t.x - g.rotation.x) * Math.min(1, dt * 4);
      if (Math.abs(dy) < 0.002) target.current = null;
    } else if (!drag.current.active) {
      g.rotation.y += drag.current.vx;
      g.rotation.x = Math.max(-0.8, Math.min(0.8, g.rotation.x + drag.current.vy));
      drag.current.vx *= 0.94;
      drag.current.vy *= 0.94;
      if (!paused && Math.abs(drag.current.vx) < 0.0005) g.rotation.y += dt * 0.05;
    }
  });

  const onDown = (e: ThreeEvent<PointerEvent>) => {
    drag.current = { x: e.clientX, y: e.clientY, vx: 0, vy: 0, active: true };
    target.current = null;
    (e.target as Element | null)?.setPointerCapture?.(e.pointerId);
  };
  const onMove = (e: ThreeEvent<PointerEvent>) => {
    const d = drag.current;
    if (!d.active || !group.current) return;
    const dx = (e.clientX - d.x) * 0.006, dy = (e.clientY - d.y) * 0.006;
    group.current.rotation.y += dx;
    group.current.rotation.x = Math.max(-0.8, Math.min(0.8, group.current.rotation.x + dy));
    d.vx = dx; d.vy = dy; d.x = e.clientX; d.y = e.clientY;
  };
  const onUp = () => { drag.current.active = false; };

  return (
    <group ref={group} rotation={[0.3, 0, 0]}>
      <mesh onPointerDown={onDown} onPointerMove={onMove} onPointerUp={onUp} onPointerLeave={onUp}>
        <sphereGeometry args={[R, 64, 64]} />
        <meshBasicMaterial color={colors.globe} transparent opacity={0.9} />
      </mesh>
      <mesh>
        <sphereGeometry args={[R * 1.002, 36, 24]} />
        <meshBasicMaterial color={colors.grid} wireframe transparent opacity={0.08} />
      </mesh>
      <points geometry={dotGeo}>
        <pointsMaterial color={colors.dot} size={0.018} sizeAttenuation transparent opacity={0.55} />
      </points>
      {arcs.map((l, i) => <primitive key={i} object={l} />)}
      {positions.map((p) => {
        const active = p.code === selected || p.code === hover;
        return (
          <group key={p.code} position={p.v}>
            <mesh
              onClick={(e) => { e.stopPropagation(); onSelect?.(p.code); }}
              onPointerOver={(e) => { e.stopPropagation(); setHover(p.code); document.body.style.cursor = "pointer"; }}
              onPointerOut={() => { setHover(null); document.body.style.cursor = ""; }}
            >
              <sphereGeometry args={[active ? 0.065 : 0.048, 20, 20]} />
              <meshBasicMaterial color={p.live ? colors.marker : colors.pending} />
            </mesh>
            <mesh>
              <sphereGeometry args={[active ? 0.13 : 0.09, 20, 20]} />
              <meshBasicMaterial color={p.live ? colors.marker : colors.pending} transparent opacity={0.18} />
            </mesh>
          </group>
        );
      })}
    </group>
  );
}

export interface InfraGlobeProps { markers: GlobeMarker[]; selected?: string; onSelect?: (code: string) => void; paused?: boolean; className?: string }

export default function InfraGlobe({ markers, selected, onSelect, paused = false, className }: InfraGlobeProps) {
  const read = React.useCallback(() => ({
    globe: token("--surface", "#0f1532"), grid: token("--primary", "#a687ff"), dot: token("--violet-300", "#c3b0ff"),
    marker: token("--accent", "#7a4bff"), pending: token("--chart-3", "#fbbf4d"), arc: token("--chart-2", "#5cc8f0"),
  }), []);
  const [colors, setColors] = React.useState(() => ({ globe: "#0f1532", grid: "#a687ff", dot: "#c3b0ff", marker: "#7a4bff", pending: "#fbbf4d", arc: "#5cc8f0" }));
  React.useEffect(() => {
    setColors(read());
    const mo = new MutationObserver(() => setColors(read()));
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
    return () => mo.disconnect();
  }, [read]);
  return (
    <div className={className} aria-hidden="true" style={{ touchAction: "pan-y" }}>
      <Canvas dpr={[1, 1.75]} camera={{ position: [0, 0, 5.1], fov: 42 }} gl={{ antialias: true, alpha: true, powerPreference: "low-power" }} frameloop={paused && !selected ? "demand" : "always"}>
        <Scene markers={markers} selected={selected} onSelect={onSelect} paused={paused} colors={colors} />
      </Canvas>
    </div>
  );
}
