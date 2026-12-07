 <script>
  import { fade } from 'svelte/transition';
  import { world } from '@stores/world'
  import Hex from '@components/map/hex/base.svelte'

  export let component = Hex,
             show = false;

  /**
   * World data keys of the hexes to draw: those in the current war.
   * @type {import('svelte/store').Readable<string[]>}
   */
  const hexes = world.hexes;
</script>

{#if show}
<svg class={ `layer ${$$props.class || ''}` } transition:fade|local>
  <slot>
    {#if component }
      {#each $hexes as name ( name ) }
        <svelte:component this={ component } {name}/>
      {/each}
    {/if}
  </slot>
</svg>
{/if}
