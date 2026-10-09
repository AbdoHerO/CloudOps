import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Link, Route, Routes, useParams } from 'react-router-dom';

function User() {
  const { id } = useParams();
  return <h1>user:{id}</h1>;
}

function App() {
  return (
    <BrowserRouter>
      <nav><Link to="/">Home</Link> <Link to="/about">About</Link> <Link to="/users/42">User 42</Link></nav>
      <p id="label">label:{import.meta.env.VITE_APP_LABEL ?? 'unset'}</p>
      <Routes>
        <Route path="/" element={<h1>vite-home</h1>} />
        <Route path="/about" element={<h1>vite-about</h1>} />
        <Route path="/users/:id" element={<User />} />
        <Route path="*" element={<h1>vite-not-found</h1>} />
      </Routes>
    </BrowserRouter>
  );
}

createRoot(document.getElementById('root')).render(<StrictMode><App /></StrictMode>);
