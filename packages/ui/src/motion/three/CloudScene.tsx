"use client";
import * as React from "react";
import { Canvas, useFrame } from "@react-three/fiber";
import * as THREE from "three";

/* Cinematic cloud-infrastructure scene: a slowly turning globe of nodes linked by arcs.
   Purely decorative (aria-hidden). Reads brand colours from CSS tokens so it follows the theme.
   Rendered only through <CloudSceneLazy>, which handles loading, fallback and device checks. */

function readToken(name: string, fallback: string) {
  if (typeof window === "undefined") return fallback;
  const v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return v || fallback;
}

function fibonacciSphere(n: number, r: number) {
  const pts: THREE.Vector3[] = [];
  const phi = Math.PI * (3 - Math.sqrt(5));
  for (let i = 0; i < n; i++) {
    const y = 1 - (i / (n - 1)) * 2;
    const rad = Math.sqrt(1 - y * y);
    const t = phi * i;
    pts.push(new THREE.Vector3(Math.cos(t) * rad * r, y * r, Math.sin(t) * rad * r));
  }
  return pts;
}

function arc(a: THREE.Vector3, b: THREE.Vector3, r: number) {
  const mid = a.clone().add(b).multiplyScalar(0.5);
  mid.normalize().multiplyScalar(r * 1.35);
  return new THREE.QuadraticBezierCurve3(a, mid, b).getPoints(32);
}

function Globe({ colors, spin }: { colors: { node: string; hub: string; arc: string; grid: string }; spin: boolean }) {
  const group = React.useRef<THREE.Group>(null);
  const R = 1.6;

  const { nodes, hubs, arcs } = React.useMemo(() => {
    const nodes = fibonacciSphere(420, R);
    const hubIdx = [12, 57, 101, 160, 214, 263, 318, 371, 399];
    const hubs = hubIdx.map((i) => nodes[i]!);
    const arcs: THREE.Vector3[][] = [];
    for (let i = 0; i < hubs.length; i++) for (let j = i + 1; j < hubs.length; j += 3) arcs.push(arc(hubs[i]!, hubs[j]!, R));
    return { nodes, hubs, arcs };
  }, []);

  const nodeGeo = React.useMemo(() => new THREE.BufferGeometry().setFromPoints(nodes), [nodes]);
  const arcLines = React.useMemo(
    () => arcs.map((p) => new THREE.Line(new THREE.BufferGeometry().setFromPoints(p), new THREE.LineBasicMaterial({ transparent: true, opacity: 0.55 }))),
    [arcs]
  );
  React.useEffect(() => {
    arcLines.forEach((l) => (l.material as THREE.LineBasicMaterial).color.set(colors.arc));
  }, [arcLines, colors.arc]);
  React.useEffect(() => () => {
    nodeGeo.dispose();
    arcLines.forEach((l) => { l.geometry.dispose(); (l.material as THREE.Material).dispose(); });
  }, [nodeGeo, arcLines]);

  useFrame((_, dt) => {
    if (spin && group.current) group.current.rotation.y += dt * 0.06;
  });

  return (
    <group ref={group} rotation={[0.35, 0, 0.08]}>
      <mesh>
        <sphereGeometry args={[R * 0.995, 48, 48]} />
        <meshBasicMaterial color={colors.grid} wireframe transparent opacity={0.07} />
      </mesh>
      <points geometry={nodeGeo}>
        <pointsMaterial color={colors.node} size={0.022} sizeAttenuation transparent opacity={0.75} />
      </points>
      {hubs.map((h, i) => (
        <mesh key={i} position={h}>
          <sphereGeometry args={[0.035, 16, 16]} />
          <meshBasicMaterial color={colors.hub} />
        </mesh>
      ))}
      {arcLines.map((l, i) => (
        <primitive key={i} object={l} />
      ))}
    </group>
  );
}

export interface CloudSceneProps {
  className?: string;
  /** Stop all animation (reduced motion, tab hidden, or off-screen). */
  paused?: boolean;
}

export default function CloudScene({ className, paused = false }: CloudSceneProps) {
  const [colors, setColors] = React.useState({ node: "#a687ff", hub: "#8a5cff", arc: "#5cc8f0", grid: "#a687ff" });
  React.useEffect(() => {
    const update = () =>
      setColors({
        node: readToken("--violet-300", "#c3b0ff"),
        hub: readToken("--accent", "#8a5cff"),
        arc: readToken("--chart-2", "#5cc8f0"),
        grid: readToken("--primary", "#a687ff"),
      });
    update();
    const mo = new MutationObserver(update);
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
    return () => mo.disconnect();
  }, []);

  return (
    <div className={className} aria-hidden="true">
      <Canvas
        dpr={[1, 1.75]}
        camera={{ position: [0, 0, 4.6], fov: 42 }}
        gl={{ antialias: true, alpha: true, powerPreference: "low-power" }}
        frameloop={paused ? "demand" : "always"}
      >
        <Globe colors={colors} spin={!paused} />
      </Canvas>
    </div>
  );
}
