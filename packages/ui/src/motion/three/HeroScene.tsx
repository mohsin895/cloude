"use client";
import * as React from "react";
import { Canvas, useFrame } from "@react-three/fiber";
import * as THREE from "three";

/* Cinematic hero backdrop: floating server slabs linked by light streams, a drifting particle
   field and travelling data pulses. The camera drifts with the pointer and pulls back as the page
   scrolls. Purely decorative (aria-hidden), never intercepts pointer events, and renders a single
   still frame under reduced motion. */

export interface HeroSceneProps { className?: string; paused?: boolean; density?: "low" | "high" }

function token(name: string, fallback: string) {
  if (typeof window === "undefined") return fallback;
  return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
}

function seeded(seed: number) {
  let s = seed;
  return () => { s = (s * 16807) % 2147483647; return (s - 1) / 2147483646; };
}

interface Slab { p: THREE.Vector3; r: THREE.Euler; s: number; speed: number; phase: number }

function Rig({ colors, density, paused }: { colors: Record<string, string>; density: "low" | "high"; paused: boolean }) {
  const root = React.useRef<THREE.Group>(null);
  const slabsRef = React.useRef<THREE.InstancedMesh>(null);
  const pulses = React.useRef<THREE.InstancedMesh>(null);
  const pointer = React.useRef({ x: 0, y: 0 });
  const dummy = React.useMemo(() => new THREE.Object3D(), []);

  const count = density === "high" ? 26 : 12;
  const slabs = React.useMemo<Slab[]>(() => {
    const rnd = seeded(7);
    return Array.from({ length: count }, (_, i) => {
      const a = (i / count) * Math.PI * 2 + rnd() * 0.6;
      const rad = 3.2 + rnd() * 3.6;
      return {
        p: new THREE.Vector3(Math.cos(a) * rad, (rnd() - 0.5) * 4.2, Math.sin(a) * rad - 4),
        r: new THREE.Euler(rnd() * 0.5, rnd() * Math.PI, rnd() * 0.4),
        s: 0.3 + rnd() * 0.5, speed: 0.15 + rnd() * 0.3, phase: rnd() * 6.28,
      };
    });
  }, [count]);

  const links = React.useMemo(() => {
    const pts: THREE.Vector3[] = [];
    const pairs: [number, number][] = [];
    slabs.forEach((a, i) => {
      slabs.forEach((b, j) => {
        if (j <= i) return;
        if (a.p.distanceTo(b.p) < (density === "high" ? 3.1 : 3.8) && pairs.length < 40) { pts.push(a.p, b.p); pairs.push([i, j]); }
      });
    });
    return { geo: new THREE.BufferGeometry().setFromPoints(pts), pairs };
  }, [slabs, density]);

  const stars = React.useMemo(() => {
    const rnd = seeded(31);
    const n = density === "high" ? 900 : 350;
    const arr = new Float32Array(n * 3);
    for (let i = 0; i < n; i++) { arr[i * 3] = (rnd() - 0.5) * 22; arr[i * 3 + 1] = (rnd() - 0.5) * 12; arr[i * 3 + 2] = -rnd() * 14 + 2; }
    const g = new THREE.BufferGeometry();
    g.setAttribute("position", new THREE.BufferAttribute(arr, 3));
    return g;
  }, [density]);

  React.useEffect(() => () => { links.geo.dispose(); stars.dispose(); }, [links, stars]);
  React.useEffect(() => {
    const move = (e: PointerEvent) => { pointer.current.x = (e.clientX / window.innerWidth) * 2 - 1; pointer.current.y = (e.clientY / window.innerHeight) * 2 - 1; };
    window.addEventListener("pointermove", move, { passive: true });
    return () => window.removeEventListener("pointermove", move);
  }, []);

  const pulseCount = Math.min(links.pairs.length, density === "high" ? 18 : 8);
  useFrame(({ clock, camera, invalidate }) => {
    const t = paused ? 0 : clock.elapsedTime;
    const scroll = Math.min(1.4, window.scrollY / Math.max(1, window.innerHeight));
    // Camera: pointer parallax plus a slow dolly-out and orbit as the page scrolls.
    camera.position.x += (pointer.current.x * 0.7 - camera.position.x + Math.sin(scroll * 1.6) * 1.2) * 0.04;
    camera.position.y += (-pointer.current.y * 0.45 - scroll * 0.9 - camera.position.y) * 0.04;
    camera.position.z += (7.4 + scroll * 2.4 - camera.position.z) * 0.05;
    camera.lookAt(0, -scroll * 0.6, -2);
    if (root.current) root.current.rotation.y = t * 0.035 + scroll * 0.5;
    const m = slabsRef.current;
    if (m) {
      slabs.forEach((s, i) => {
        dummy.position.set(s.p.x, s.p.y + Math.sin(t * s.speed + s.phase) * 0.18, s.p.z);
        dummy.rotation.set(s.r.x, s.r.y + t * s.speed * 0.2, s.r.z);
        dummy.scale.set(s.s * 1.5, s.s * 0.2, s.s);
        dummy.updateMatrix();
        m.setMatrixAt(i, dummy.matrix);
      });
      m.instanceMatrix.needsUpdate = true;
    }
    const p = pulses.current;
    if (p) {
      for (let i = 0; i < pulseCount; i++) {
        const [a, b] = links.pairs[i]!;
        const k = (t * 0.25 + i * 0.173) % 1;
        dummy.position.lerpVectors(slabs[a]!.p, slabs[b]!.p, paused ? 0.5 : k);
        dummy.rotation.set(0, 0, 0);
        dummy.scale.setScalar(0.06);
        dummy.updateMatrix();
        p.setMatrixAt(i, dummy.matrix);
      }
      p.instanceMatrix.needsUpdate = true;
    }
    if (paused) invalidate();
  });

  return (
    <group ref={root}>
      <ambientLight intensity={0.55} />
      <pointLight position={[3, 3, 3]} intensity={38} color={colors.accent} />
      <pointLight position={[-4, -2, 1]} intensity={22} color={colors.cool} />
      <instancedMesh ref={slabsRef} args={[undefined, undefined, count]}>
        <boxGeometry args={[1, 1, 1]} />
        <meshStandardMaterial color={colors.slab} metalness={0.55} roughness={0.32} emissive={colors.accent} emissiveIntensity={0.18} transparent opacity={0.82} />
      </instancedMesh>
      <lineSegments geometry={links.geo}><lineBasicMaterial color={colors.cool} transparent opacity={0.22} /></lineSegments>
      <instancedMesh ref={pulses} args={[undefined, undefined, Math.max(1, pulseCount)]}>
        <sphereGeometry args={[1, 10, 10]} />
        <meshBasicMaterial color={colors.pulse} />
      </instancedMesh>
      <points geometry={stars}><pointsMaterial color={colors.star} size={0.025} sizeAttenuation transparent opacity={0.6} depthWrite={false} /></points>
    </group>
  );
}

export default function HeroScene({ className, paused = false, density = "high" }: HeroSceneProps) {
  const read = React.useCallback(() => ({
    accent: token("--accent", "#8450f2"), cool: token("--chart-2", "#5cc8f0"), slab: token("--violet-700", "#4a1fb8"),
    pulse: token("--violet-200", "#d9ccff"), star: token("--violet-300", "#c3b0ff"),
  }), []);
  const [colors, setColors] = React.useState(() => ({ accent: "#8450f2", cool: "#5cc8f0", slab: "#4a1fb8", pulse: "#d9ccff", star: "#c3b0ff" }));
  React.useEffect(() => {
    setColors(read());
    const mo = new MutationObserver(() => setColors(read()));
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
    return () => mo.disconnect();
  }, [read]);
  return (
    <div className={`nc-hero3d ${className ?? ""}`} aria-hidden="true" style={{ pointerEvents: "none" }}>
      <Canvas dpr={[1, density === "high" ? 1.6 : 1.2]} camera={{ position: [0, 0, 7.4], fov: 50 }} frameloop={paused ? "demand" : "always"} gl={{ antialias: density === "high", alpha: true, powerPreference: "low-power" }}>
        <Rig colors={colors} density={density} paused={paused} />
      </Canvas>
    </div>
  );
}
