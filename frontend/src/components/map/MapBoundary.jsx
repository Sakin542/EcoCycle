import { Component } from 'react'

/** If a map fails (tiles, WebGL, a bad coordinate), show a note instead of blanking the page. */
export default class MapBoundary extends Component {
  state = { failed: false }

  static getDerivedStateFromError() {
    return { failed: true }
  }

  componentDidCatch(error) {
    console.error('Map failed to render', error)
  }

  render() {
    if (this.state.failed) {
      return (
        <div
          className="grid h-full min-h-[200px] place-items-center rounded-xl bg-sage-50 p-4 text-center text-sm text-ink/70 ring-1 ring-ink/10"
          role="status"
        >
          The map couldn’t load. You can still type the latitude and longitude.
        </div>
      )
    }
    return this.props.children
  }
}
